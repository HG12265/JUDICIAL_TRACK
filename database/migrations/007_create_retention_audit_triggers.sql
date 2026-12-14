-- Migration 007: Retention, Destruction Governance, Audit Logs & Immutability Triggers
-- Configurable retention rules (no hardcoded official periods) and database-level history protection.

CREATE TABLE IF NOT EXISTS retention_policies (
    policy_id                            SMALLSERIAL PRIMARY KEY,
    policy_code                          VARCHAR(50)  NOT NULL UNIQUE,
    policy_name                          VARCHAR(150) NOT NULL,
    case_type                            VARCHAR(60)  NULL,
    retention_years                      INTEGER      NULL CHECK (retention_years IS NULL OR retention_years > 0),
    requires_competent_authority_approval BOOLEAN     NOT NULL DEFAULT TRUE,
    is_active                            BOOLEAN      NOT NULL DEFAULT TRUE,
    notes                                TEXT         NULL
);

CREATE TABLE IF NOT EXISTS retention_reviews (
    review_id            BIGSERIAL PRIMARY KEY,
    case_id              BIGINT      NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id            BIGINT      NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    policy_id            SMALLINT    NOT NULL REFERENCES retention_policies(policy_id) ON DELETE RESTRICT,
    review_date          DATE        NOT NULL,
    eligibility_status   VARCHAR(30) NOT NULL
        CHECK (eligibility_status IN ('ELIGIBLE', 'NOT_ELIGIBLE', 'LEGAL_HOLD', 'PRESERVED_PERMANENTLY')),
    legal_hold_flag      BOOLEAN     NOT NULL DEFAULT FALSE,
    legal_hold_reason    TEXT        NULL,
    reviewed_by_staff_id BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    created_at           TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_retention_legal_hold
        CHECK (NOT legal_hold_flag OR eligibility_status = 'LEGAL_HOLD')
);

CREATE TABLE IF NOT EXISTS destruction_approvals (
    approval_id              BIGSERIAL PRIMARY KEY,
    review_id                BIGINT       NOT NULL REFERENCES retention_reviews(review_id) ON DELETE RESTRICT,
    approval_status          VARCHAR(30)  NOT NULL DEFAULT 'PENDING'
        CHECK (approval_status IN ('PENDING', 'APPROVED', 'REJECTED', 'DEFERRED')),
    requested_by_staff_id    BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    requested_at             TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    competent_authority_name VARCHAR(150) NULL,
    authority_order_reference VARCHAR(150) NULL,
    decided_by_staff_id      BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    decided_at               TIMESTAMPTZ  NULL,
    decision_notes           TEXT         NULL,
    CONSTRAINT uq_destruction_approvals_id_status UNIQUE (approval_id, approval_status)
);

CREATE TABLE IF NOT EXISTS destruction_records (
    destruction_record_id BIGSERIAL PRIMARY KEY,
    approval_id           BIGINT       NOT NULL UNIQUE,
    approval_status_guard VARCHAR(30)  NOT NULL DEFAULT 'APPROVED' CHECK (approval_status_guard = 'APPROVED'),
    bundle_id             BIGINT       NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    executed_at           TIMESTAMPTZ  NOT NULL,
    execution_method      VARCHAR(100) NOT NULL,
    executed_by_staff_id  BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    witness_staff_id      BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    certificate_reference VARCHAR(150) NOT NULL UNIQUE,
    remarks               TEXT         NULL,
    CONSTRAINT fk_destruction_records_approved
        FOREIGN KEY (approval_id, approval_status_guard)
        REFERENCES destruction_approvals(approval_id, approval_status)
        ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS audit_logs (
    audit_log_id     BIGSERIAL PRIMARY KEY,
    actor_user_id    BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    module_code      VARCHAR(50) NOT NULL,
    action_type      VARCHAR(60) NOT NULL,
    target_table     VARCHAR(80) NOT NULL,
    target_record_id VARCHAR(80) NOT NULL,
    before_state     JSONB       NULL,
    after_state      JSONB       NULL,
    source_ip        INET        NULL,
    occurred_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- =========================================================================
-- Trigger Functions for Timestamp Maintenance & Immutability Protection
-- =========================================================================

CREATE OR REPLACE FUNCTION fn_set_updated_at()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    NEW.updated_at := NOW();
    RETURN NEW;
END;
$$;

CREATE OR REPLACE FUNCTION fn_prevent_record_delete()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Deletion is prohibited on protected judicial table: %', TG_TABLE_NAME
        USING ERRCODE = '42501';
END;
$$;

CREATE OR REPLACE FUNCTION fn_prevent_immutable_mutation()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Modification or deletion is prohibited on immutable ledger table: %', TG_TABLE_NAME
        USING ERRCODE = '42501';
END;
$$;

-- Apply updated_at triggers
DO $$
DECLARE
    tbl TEXT;
BEGIN
    FOREACH tbl IN ARRAY ARRAY[
        'courts', 'sections', 'section_tables', 'staff', 'users',
        'cases', 'case_bundles', 'documents', 'adr_referrals',
        'perusal_requests', 'records_requisitions', 'administrative_requests',
        'case_properties'
    ]
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_%I_updated_at ON %I;', tbl, tbl);
        EXECUTE format(
            'CREATE TRIGGER trg_%I_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION fn_set_updated_at();',
            tbl, tbl
        );
    END LOOP;
END;
$$;

-- Enforce append-only immutability on audit_logs and custody_history
DROP TRIGGER IF EXISTS trg_audit_logs_immutable ON audit_logs;
CREATE TRIGGER trg_audit_logs_immutable
    BEFORE UPDATE OR DELETE ON audit_logs
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

DROP TRIGGER IF EXISTS trg_custody_history_immutable ON custody_history;
CREATE TRIGGER trg_custody_history_immutable
    BEFORE UPDATE OR DELETE ON custody_history
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

-- Prevent deletion of core judicial records and movement history
DO $$
DECLARE
    protected_tbl TEXT;
BEGIN
    FOREACH protected_tbl IN ARRAY ARRAY[
        'cases', 'case_bundles', 'documents', 'movements', 'movement_receipts', 'court_transfers'
    ]
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_%I_no_delete ON %I;', protected_tbl, protected_tbl);
        EXECUTE format(
            'CREATE TRIGGER trg_%I_no_delete BEFORE DELETE ON %I FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();',
            protected_tbl, protected_tbl
        );
    END LOOP;
END;
$$;
