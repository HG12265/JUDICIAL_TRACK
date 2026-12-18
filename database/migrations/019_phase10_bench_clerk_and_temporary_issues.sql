-- Migration 019: Phase 10 Bench Clerk Central Working Custody, Responsibility Assignment History & Temporary Issue Lifecycle
-- Preserves permanent case numbers, QR tokens, sealing history, scrutiny records, and existing movement rows.

CREATE TABLE IF NOT EXISTS case_bench_assignments (
    bench_assignment_id  BIGSERIAL PRIMARY KEY,
    case_id              BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id            BIGINT       NOT NULL,
    court_id             SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    bench_section_id     BIGINT       NOT NULL,
    bench_table_id       BIGINT       NULL,
    scope_key            VARCHAR(20)  GENERATED ALWAYS AS (court_id::TEXT) STORED,
    assignment_reason    VARCHAR(40)  NOT NULL DEFAULT 'INITIAL_BENCH_RECEIPT'
        CHECK (assignment_reason IN (
            'INITIAL_BENCH_RECEIPT',
            'HISTORICAL_RECONCILIATION',
            'AUTHORISED_REASSIGNMENT',
            'INTER_COURT_TRANSFER'
        )),
    source_receipt_id    BIGINT       NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    assigned_by_staff_id BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    assigned_by_user_id  BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    is_active            BOOLEAN      NOT NULL DEFAULT TRUE,
    assigned_at          TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    superseded_at        TIMESTAMPTZ  NULL,
    superseded_by_user_id BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    notes                TEXT         NULL,
    CONSTRAINT fk_cba_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_cba_section
        FOREIGN KEY (bench_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_cba_table
        FOREIGN KEY (bench_table_id, bench_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT chk_cba_superseded_state
        CHECK (
            (is_active = TRUE AND superseded_at IS NULL)
            OR (is_active = FALSE AND superseded_at IS NOT NULL)
        )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_case_bench_assignments_one_active_per_case
    ON case_bench_assignments (case_id)
    WHERE is_active = TRUE;

CREATE INDEX IF NOT EXISTS idx_case_bench_assignments_scope
    ON case_bench_assignments (court_id, bench_section_id, bench_table_id)
    WHERE is_active = TRUE;

CREATE INDEX IF NOT EXISTS idx_case_bench_assignments_history
    ON case_bench_assignments (case_id, assigned_at DESC);

DROP TRIGGER IF EXISTS trg_case_bench_assignments_no_delete ON case_bench_assignments;
CREATE TRIGGER trg_case_bench_assignments_no_delete
    BEFORE DELETE ON case_bench_assignments
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

ALTER TABLE cases
    ADD COLUMN IF NOT EXISTS responsible_bench_section_id BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS responsible_bench_table_id   BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS latest_bench_assignment_id   BIGINT NULL REFERENCES case_bench_assignments(bench_assignment_id) ON DELETE RESTRICT;

CREATE INDEX IF NOT EXISTS idx_cases_bench_scope
    ON cases (responsible_bench_section_id, responsible_bench_table_id)
    WHERE responsible_bench_section_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS temporary_issues (
    temporary_issue_id           BIGSERIAL PRIMARY KEY,
    case_id                      BIGINT       NOT NULL,
    bundle_id                    BIGINT       NOT NULL,
    bench_assignment_id          BIGINT       NOT NULL REFERENCES case_bench_assignments(bench_assignment_id) ON DELETE RESTRICT,
    responsible_court_id         SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    responsible_bench_section_id BIGINT       NOT NULL,
    responsible_bench_table_id   BIGINT       NULL,
    responsible_scope_key        VARCHAR(20)  GENERATED ALWAYS AS (responsible_court_id::TEXT) STORED,
    outbound_movement_id         BIGINT       NOT NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    outbound_receipt_id          BIGINT       NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    return_movement_id           BIGINT       NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    return_receipt_id            BIGINT       NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    destination_section_type_code VARCHAR(40) NULL,
    destination_court_id         SMALLINT     NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    destination_section_id       BIGINT       NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    destination_table_id         BIGINT       NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    purpose_id                   SMALLINT     NOT NULL REFERENCES movement_purposes(purpose_id) ON DELETE RESTRICT,
    issue_status                 VARCHAR(30)  NOT NULL DEFAULT 'OUTBOUND_IN_TRANSIT'
        CHECK (issue_status IN (
            'OUTBOUND_IN_TRANSIT',
            'RECEIVED_AT_DESTINATION',
            'RETURN_IN_TRANSIT',
            'RETURNED_TO_BENCH_CLERK'
        )),
    issued_by_staff_id           BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    issued_by_user_id            BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    issued_at                    TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    destination_received_at      TIMESTAMPTZ  NULL,
    return_dispatched_at         TIMESTAMPTZ  NULL,
    returned_at                  TIMESTAMPTZ  NULL,
    remarks                      TEXT         NULL,
    CONSTRAINT fk_ti_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_ti_resp_section
        FOREIGN KEY (responsible_bench_section_id, responsible_scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_ti_resp_table
        FOREIGN KEY (responsible_bench_table_id, responsible_bench_section_id, responsible_scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_temporary_issues_one_open_per_bundle
    ON temporary_issues (bundle_id)
    WHERE issue_status <> 'RETURNED_TO_BENCH_CLERK';

CREATE INDEX IF NOT EXISTS idx_temporary_issues_bench_scope
    ON temporary_issues (responsible_bench_section_id, responsible_bench_table_id, issued_at DESC);

CREATE INDEX IF NOT EXISTS idx_temporary_issues_case_status
    ON temporary_issues (case_id, issue_status, issued_at DESC);

DROP TRIGGER IF EXISTS trg_temporary_issues_no_delete ON temporary_issues;
CREATE TRIGGER trg_temporary_issues_no_delete
    BEFORE DELETE ON temporary_issues
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS expected_return_section_id BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS expected_return_table_id   BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT;

CREATE INDEX IF NOT EXISTS idx_movements_expected_return
    ON movements (expected_return_section_id, expected_return_table_id)
    WHERE expected_return_section_id IS NOT NULL;
