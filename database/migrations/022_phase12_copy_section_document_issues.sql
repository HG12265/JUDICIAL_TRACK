-- ============================================================================
-- Migration: 022_phase12_copy_section_document_issues.sql
-- Purpose:   Phase 12 — Copy Section Individual Physical Document QR Dispatch,
--            Receipt, Return, and Bundle Reinsertion Tracking.
-- Policy:    - Strictly non-destructive. Never alters previously applied migrations.
--            - Preserves Phase 10 temporary_issues (bundle-level) intact.
--            - Adds RETURNED_PENDING_REINSERTION to documents.physical_presence_status.
--            - Introduces document_temporary_issues so multiple different documents
--              from the same bundle can be independently issued simultaneously,
--              while enforcing strictly one open issue per individual document.
--            - Adds document-specific workflow rules BENCH_TO_COPY_DOCUMENT and
--              COPY_DOCUMENT_TO_BENCH.
-- ============================================================================

-- 1. Extend documents.physical_presence_status CHECK constraint cleanly
ALTER TABLE documents
    DROP CONSTRAINT IF EXISTS documents_physical_presence_status_check;

ALTER TABLE documents
    ADD CONSTRAINT documents_physical_presence_status_check
    CHECK (physical_presence_status IN (
        'IN_BUNDLE',
        'DETACHED_IN_TRANSIT',
        'DETACHED_AT_SECTION',
        'RETURNED_PENDING_REINSERTION',
        'RETURNED_TO_BUNDLE',
        'ARCHIVED',
        'MISSING_REPORTED'
    ));

-- 2. Add document-specific workflow rules for Copy Section round-trip
INSERT INTO workflow_rules (
    rule_code, source_section_type_id, destination_section_type_id, purpose_id,
    requires_same_court, requires_authorisation_ref, notes
)
SELECT
    v.rule_code, src.section_type_id, dst.section_type_id, p.purpose_id,
    v.requires_same_court, v.requires_authorisation_ref, v.notes
FROM (
    VALUES
        ('BENCH_TO_COPY_DOCUMENT', 'BENCH_CLERK', 'COPY',        'COPY_PREPARATION',   TRUE, FALSE, 'Bench Clerk dispatches an individual physical document QR to same-court Copy Section.'),
        ('COPY_DOCUMENT_TO_BENCH', 'COPY',        'BENCH_CLERK', 'ADJOURNMENT_RETURN', TRUE, FALSE, 'Copy Section returns an individual physical document QR to its concerned Bench Clerk.')
) AS v(rule_code, src_code, dst_code, purpose_code, requires_same_court, requires_authorisation_ref, notes)
JOIN section_types src ON src.type_code = v.src_code
JOIN section_types dst ON dst.type_code = v.dst_code
JOIN movement_purposes p ON p.purpose_code = v.purpose_code
ON CONFLICT (rule_code) DO NOTHING;

-- 3. Create independent document-level temporary issue lifecycle table
CREATE TABLE IF NOT EXISTS document_temporary_issues (
    doc_issue_id                   BIGSERIAL    PRIMARY KEY,
    case_id                        BIGINT       NOT NULL,
    bundle_id                      BIGINT       NOT NULL,
    document_id                    BIGINT       NOT NULL,
    bench_assignment_id            BIGINT       NOT NULL REFERENCES case_bench_assignments(bench_assignment_id) ON DELETE RESTRICT,
    responsible_court_id           SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    responsible_bench_section_id   BIGINT       NOT NULL,
    responsible_bench_table_id     BIGINT       NULL,
    responsible_scope_key          VARCHAR(20)  GENERATED ALWAYS AS (responsible_court_id::TEXT) STORED,
    outbound_movement_id           BIGINT       NOT NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    outbound_receipt_id            BIGINT       NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    return_movement_id             BIGINT       NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    return_receipt_id              BIGINT       NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    destination_section_type_code  VARCHAR(40)  NULL,
    destination_court_id           SMALLINT     NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    destination_section_id         BIGINT       NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    destination_table_id           BIGINT       NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    purpose_id                     SMALLINT     NOT NULL REFERENCES movement_purposes(purpose_id) ON DELETE RESTRICT,
    issue_status                   VARCHAR(30)  NOT NULL DEFAULT 'OUTBOUND_IN_TRANSIT'
        CHECK (issue_status IN (
            'OUTBOUND_IN_TRANSIT',
            'RECEIVED_AT_DESTINATION',
            'RETURN_IN_TRANSIT',
            'RETURNED_TO_BENCH_CLERK'
        )),
    reinsertion_status             VARCHAR(30)  NOT NULL DEFAULT 'NOT_APPLICABLE'
        CHECK (reinsertion_status IN (
            'NOT_APPLICABLE',
            'PENDING_REINSERTION',
            'REINSERTED_INTO_BUNDLE'
        )),
    issued_by_staff_id             BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    issued_by_user_id              BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    issued_at                      TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    destination_received_at        TIMESTAMPTZ  NULL,
    return_dispatched_at           TIMESTAMPTZ  NULL,
    returned_at                    TIMESTAMPTZ  NULL,
    reinserted_at                  TIMESTAMPTZ  NULL,
    reinserted_by_staff_id         BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    reinserted_by_user_id          BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    reinsertion_bundle_section_id  BIGINT       NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    reinsertion_bundle_table_id    BIGINT       NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    reinsertion_notes              TEXT         NULL,
    remarks                        TEXT         NULL,
    CONSTRAINT fk_dti_doc_bundle_case
        FOREIGN KEY (document_id, bundle_id, case_id)
        REFERENCES documents(document_id, bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_dti_resp_section
        FOREIGN KEY (responsible_bench_section_id, responsible_scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_dti_resp_table
        FOREIGN KEY (responsible_bench_table_id, responsible_bench_section_id, responsible_scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT chk_dti_reinsertion_consistency
        CHECK (
            reinsertion_status <> 'REINSERTED_INTO_BUNDLE'
            OR (
                issue_status = 'RETURNED_TO_BENCH_CLERK'
                AND reinserted_at IS NOT NULL
                AND reinserted_by_staff_id IS NOT NULL
                AND reinserted_by_user_id IS NOT NULL
            )
        )
);

-- Enforce strictly one open temporary issue per individual physical document
CREATE UNIQUE INDEX IF NOT EXISTS uq_doc_temp_issues_one_open_per_document
    ON document_temporary_issues (document_id)
    WHERE issue_status <> 'RETURNED_TO_BENCH_CLERK';

CREATE INDEX IF NOT EXISTS idx_doc_temp_issues_bundle_status
    ON document_temporary_issues (bundle_id, issue_status, reinsertion_status);

CREATE INDEX IF NOT EXISTS idx_doc_temp_issues_bench_scope
    ON document_temporary_issues (responsible_bench_section_id, responsible_bench_table_id, issued_at DESC);

CREATE INDEX IF NOT EXISTS idx_doc_temp_issues_dest_scope
    ON document_temporary_issues (destination_section_id, destination_table_id, issue_status);

DROP TRIGGER IF EXISTS trg_doc_temp_issues_no_delete ON document_temporary_issues;
CREATE TRIGGER trg_doc_temp_issues_no_delete
    BEFORE DELETE ON document_temporary_issues
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();
