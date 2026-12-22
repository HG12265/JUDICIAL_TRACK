-- ============================================================================
-- Migration: 028_staff_qr_pin_authentication.sql
-- Purpose:   Approved Authentication Enhancement — Staff QR Code Scan +
--            Secret PIN Login alongside existing Username + Password Login.
-- Policy:    - Strictly non-destructive. Never alters previously applied migrations.
--            - Stores ONLY one-way SHA-256 credential_digest (never raw QR token).
--            - Stores ONLY password_hash() pin_hash (never plaintext PIN).
--            - Separate tables from case bundle/document qr_codes & tracked_entities.
--            - Enforces immutable credential audit trail (no hard deletes).
--            - Phase 15 (Miscellaneous Section) remains ON HOLD.
-- ============================================================================

-- 1. Staff QR + Secret PIN Credential Registry (strictly separate from bundle/document qr_codes)
CREATE TABLE IF NOT EXISTS staff_qr_credentials (
    staff_qr_credential_id BIGSERIAL    PRIMARY KEY,
    user_id                BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    credential_digest      CHAR(64)     NOT NULL,
    credential_version     INTEGER      NOT NULL DEFAULT 1,
    credential_status      VARCHAR(24)  NOT NULL DEFAULT 'PENDING_PIN_SETUP'
        CHECK (credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED', 'REVOKED')),
    pin_hash               TEXT         NULL,
    issued_by_user_id      BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    issued_at              TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    pin_created_at         TIMESTAMPTZ  NULL,
    pin_changed_at         TIMESTAMPTZ  NULL,
    last_used_at           TIMESTAMPTZ  NULL,
    failed_pin_attempts    INTEGER      NOT NULL DEFAULT 0 CHECK (failed_pin_attempts >= 0),
    locked_until           TIMESTAMPTZ  NULL,
    revoked_at             TIMESTAMPTZ  NULL,
    revoked_by_user_id     BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    revocation_reason      VARCHAR(255) NULL,
    created_at             TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at             TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_staff_qr_credentials_digest UNIQUE (credential_digest),
    CONSTRAINT chk_staff_qr_digest_hex CHECK (credential_digest ~ '^[0-9a-f]{64}$'),
    CONSTRAINT chk_staff_qr_version_pos CHECK (credential_version >= 1),
    CONSTRAINT chk_staff_qr_active_has_pin CHECK (
        credential_status <> 'ACTIVE' OR pin_hash IS NOT NULL
    )
);

-- At most one non-revoked credential per user (revoked history rows retained for audit)
CREATE UNIQUE INDEX IF NOT EXISTS uq_staff_qr_one_non_revoked_per_user
    ON staff_qr_credentials (user_id)
    WHERE credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED');

CREATE INDEX IF NOT EXISTS idx_staff_qr_credentials_user_status
    ON staff_qr_credentials (user_id, credential_status);

CREATE INDEX IF NOT EXISTS idx_staff_qr_credentials_locked_until
    ON staff_qr_credentials (locked_until)
    WHERE locked_until IS NOT NULL;

DROP TRIGGER IF EXISTS trg_staff_qr_credentials_no_delete ON staff_qr_credentials;
CREATE TRIGGER trg_staff_qr_credentials_no_delete
    BEFORE DELETE ON staff_qr_credentials
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

-- 2. Single-Use, Short-Lived, Session-Bound QR Authentication Challenges
CREATE TABLE IF NOT EXISTS staff_qr_auth_challenges (
    challenge_id           BIGSERIAL   PRIMARY KEY,
    challenge_token_digest CHAR(64)    NOT NULL,
    credential_id          BIGINT      NOT NULL REFERENCES staff_qr_credentials(staff_qr_credential_id) ON DELETE RESTRICT,
    user_id                BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    credential_version     INTEGER     NOT NULL,
    session_hash           CHAR(64)    NOT NULL,
    status                 VARCHAR(16) NOT NULL DEFAULT 'PENDING'
        CHECK (status IN ('PENDING', 'CONSUMED', 'EXPIRED', 'REVOKED')),
    source_ip              INET        NULL,
    expires_at             TIMESTAMPTZ NOT NULL,
    created_at             TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    consumed_at            TIMESTAMPTZ NULL,
    CONSTRAINT uq_staff_qr_challenge_digest UNIQUE (challenge_token_digest),
    CONSTRAINT chk_staff_qr_challenge_hex CHECK (challenge_token_digest ~ '^[0-9a-f]{64}$'),
    CONSTRAINT chk_staff_qr_session_hash_hex CHECK (session_hash ~ '^[0-9a-f]{64}$')
);

CREATE INDEX IF NOT EXISTS idx_staff_qr_challenges_lookup
    ON staff_qr_auth_challenges (session_hash, status, expires_at);

CREATE INDEX IF NOT EXISTS idx_staff_qr_challenges_cred
    ON staff_qr_auth_challenges (credential_id, status);

-- 3. Extend login_history with auth_method ('PASSWORD' or 'STAFF_QR_PIN')
ALTER TABLE login_history
    ADD COLUMN IF NOT EXISTS auth_method VARCHAR(20) NOT NULL DEFAULT 'PASSWORD';

ALTER TABLE login_history
    DROP CONSTRAINT IF EXISTS chk_login_history_auth_method;

ALTER TABLE login_history
    ADD CONSTRAINT chk_login_history_auth_method
    CHECK (auth_method IN ('PASSWORD', 'STAFF_QR_PIN'));

CREATE INDEX IF NOT EXISTS idx_login_history_method_occurred
    ON login_history (auth_method, occurred_at DESC);

-- 4. Keep updated_at current on staff_qr_credentials
CREATE OR REPLACE FUNCTION fn_touch_staff_qr_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at := NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_staff_qr_credentials_updated_at ON staff_qr_credentials;
CREATE TRIGGER trg_staff_qr_credentials_updated_at
    BEFORE UPDATE ON staff_qr_credentials
    FOR EACH ROW EXECUTE FUNCTION fn_touch_staff_qr_updated_at();
