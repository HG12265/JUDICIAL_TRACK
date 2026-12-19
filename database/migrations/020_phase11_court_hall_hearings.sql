-- Migration 020: Phase 11 Court Hall Hearing Outcomes, Adjournments & Authorised Final Disposal Confirmation
-- Preserves permanent case numbers, QR tokens, custody ledgers, temporary_issues, and Bench Clerk responsibility.

INSERT INTO permissions (permission_code, module_code, description)
VALUES
    ('HEARING_RECORD', 'SPECIAL_WORKFLOWS', 'Record authorised Court Hall hearing proceedings and adjournment dates for bundles in Court Hall custody.'),
    ('CASE_FINAL_DISPOSAL_CONFIRM', 'SPECIAL_WORKFLOWS', 'Confirm authorised final case disposal outcomes inside Court Hall proceedings.')
ON CONFLICT (permission_code) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'HEARING_RECORD'
WHERE r.role_code IN ('SUPER_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'CASE_FINAL_DISPOSAL_CONFIRM'
WHERE r.role_code IN ('SUPER_ADMIN', 'SECTION_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;

CREATE TABLE IF NOT EXISTS hearing_outcomes (
    outcome_code                   VARCHAR(40)  PRIMARY KEY,
    outcome_name                   VARCHAR(120) NOT NULL UNIQUE,
    requires_next_hearing_date     BOOLEAN      NOT NULL DEFAULT FALSE,
    allows_next_hearing_date       BOOLEAN      NOT NULL DEFAULT FALSE,
    is_administrative_only         BOOLEAN      NOT NULL DEFAULT FALSE,
    triggers_disposal_confirmation BOOLEAN      NOT NULL DEFAULT FALSE,
    display_order                  SMALLINT     NOT NULL,
    is_active                      BOOLEAN      NOT NULL DEFAULT TRUE
);

INSERT INTO hearing_outcomes (
    outcome_code, outcome_name, requires_next_hearing_date, allows_next_hearing_date,
    is_administrative_only, triggers_disposal_confirmation, display_order
)
VALUES
    ('ADJOURNED',                   'Adjourned',                              TRUE,  TRUE,  FALSE, FALSE, 1),
    ('FURTHER_PROCEEDINGS_PENDING', 'Further Proceedings Pending',            FALSE, TRUE,  FALSE, FALSE, 2),
    ('JUDGMENT_RESERVED',           'Judgment Reserved',                      FALSE, TRUE,  FALSE, FALSE, 3),
    ('FINAL_DISPOSAL',              'Final Disposal (Confirmed)',             FALSE, FALSE, FALSE, TRUE,  4),
    ('RETURNED_WITHOUT_HEARING',    'Returned Without Hearing (Administrative)', FALSE, TRUE, TRUE, FALSE, 5)
ON CONFLICT (outcome_code) DO NOTHING;

CREATE TABLE IF NOT EXISTS case_hearings (
    hearing_id                     BIGSERIAL    PRIMARY KEY,
    case_id                        BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id                      BIGINT       NOT NULL,
    temporary_issue_id             BIGINT       NULL REFERENCES temporary_issues(temporary_issue_id) ON DELETE RESTRICT,
    movement_receipt_id            BIGINT       NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    hearing_sequence               INTEGER      NOT NULL CHECK (hearing_sequence > 0),
    court_id                       SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    court_hall_section_id          BIGINT       NOT NULL,
    court_hall_table_id            BIGINT       NULL,
    scope_key                      VARCHAR(20)  GENERATED ALWAYS AS (court_id::TEXT) STORED,
    responsible_bench_section_id   BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    responsible_bench_table_id     BIGINT       NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    actual_hearing_date            DATE         NOT NULL,
    outcome_code                   VARCHAR(40)  NOT NULL REFERENCES hearing_outcomes(outcome_code) ON DELETE RESTRICT,
    next_hearing_date              DATE         NULL,
    next_date_pending              BOOLEAN      NOT NULL DEFAULT FALSE,
    order_reference                VARCHAR(150) NULL,
    is_disposal_confirmed          BOOLEAN      NOT NULL DEFAULT FALSE,
    confirmed_disposal_date        DATE         NULL,
    disposal_confirmed_by_staff_id BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    disposal_confirmed_by_user_id  BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    disposal_confirmed_at          TIMESTAMPTZ  NULL,
    remarks                        TEXT         NULL,
    submission_token               VARCHAR(64)  NOT NULL UNIQUE,
    supersedes_hearing_id          BIGINT       NULL REFERENCES case_hearings(hearing_id) ON DELETE RESTRICT,
    recorded_by_staff_id           BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    recorded_by_user_id            BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    recorded_at                    TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_case_hearings_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_case_hearings_section
        FOREIGN KEY (court_hall_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_case_hearings_table
        FOREIGN KEY (court_hall_table_id, court_hall_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT uq_case_hearings_case_seq UNIQUE (case_id, hearing_sequence),
    CONSTRAINT chk_case_hearings_next_date
        CHECK (next_hearing_date IS NULL OR next_hearing_date >= actual_hearing_date),
    CONSTRAINT chk_case_hearings_adjournment
        CHECK (
            outcome_code <> 'ADJOURNED'
            OR next_hearing_date IS NOT NULL
            OR next_date_pending = TRUE
        ),
    CONSTRAINT chk_case_hearings_disposal
        CHECK (
            (is_disposal_confirmed = FALSE AND confirmed_disposal_date IS NULL AND disposal_confirmed_at IS NULL)
            OR (
                is_disposal_confirmed = TRUE
                AND outcome_code = 'FINAL_DISPOSAL'
                AND confirmed_disposal_date IS NOT NULL
                AND order_reference IS NOT NULL
                AND length(btrim(order_reference)) > 0
                AND disposal_confirmed_by_staff_id IS NOT NULL
                AND disposal_confirmed_by_user_id IS NOT NULL
                AND disposal_confirmed_at IS NOT NULL
            )
        )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_case_hearings_one_confirmed_disposal
    ON case_hearings (case_id)
    WHERE is_disposal_confirmed = TRUE;

CREATE INDEX IF NOT EXISTS idx_case_hearings_case_date
    ON case_hearings (case_id, actual_hearing_date DESC, hearing_sequence DESC);

CREATE INDEX IF NOT EXISTS idx_case_hearings_hall_dates
    ON case_hearings (court_hall_section_id, court_hall_table_id, actual_hearing_date, next_hearing_date);

CREATE INDEX IF NOT EXISTS idx_case_hearings_temp_issue
    ON case_hearings (temporary_issue_id)
    WHERE temporary_issue_id IS NOT NULL;

DROP TRIGGER IF EXISTS trg_case_hearings_immutable ON case_hearings;
CREATE TRIGGER trg_case_hearings_immutable
    BEFORE UPDATE OR DELETE ON case_hearings
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

ALTER TABLE cases
    ADD COLUMN IF NOT EXISTS latest_hearing_id           BIGINT      NULL REFERENCES case_hearings(hearing_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS latest_hearing_date         DATE        NULL,
    ADD COLUMN IF NOT EXISTS latest_hearing_outcome_code VARCHAR(40) NULL REFERENCES hearing_outcomes(outcome_code) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS next_hearing_date           DATE        NULL,
    ADD COLUMN IF NOT EXISTS next_hearing_date_pending   BOOLEAN     NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS is_pending_storage          BOOLEAN     NOT NULL DEFAULT FALSE;

CREATE INDEX IF NOT EXISTS idx_cases_next_hearing
    ON cases (current_court_id, responsible_bench_section_id, next_hearing_date)
    WHERE next_hearing_date IS NOT NULL;
