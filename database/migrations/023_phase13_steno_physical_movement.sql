-- ============================================================================
-- Migration: 023_phase13_steno_physical_movement.sql
-- Purpose:   Phase 13 — Steno Section (Civil & Crime Divisions) QR-Based
--            Physical Case Bundle Movement Tracking.
-- Policy:    - Strictly non-destructive. Never alters previously applied migrations.
--            - Preserves existing STENO section_type and temporary_issues table.
--            - Adds optional sections.steno_division ('CIVIL' or 'CRIME') so each
--              court can configure Civil Steno, Crime Steno, both, or neither,
--              with independent work tables and staff assignments.
--            - Adds movement purpose STENO_RETURN and workflow rules:
--              BENCH_TO_STENO_CIVIL, BENCH_TO_STENO_CRIME,
--              STENO_CIVIL_TO_BENCH, STENO_CRIME_TO_BENCH.
--            - Does NOT introduce judgement, typing, questioning, or hearing tables.
-- ============================================================================

-- 1. Add configurable division column for STENO sections (NULL for all non-Steno sections)
ALTER TABLE sections
    ADD COLUMN IF NOT EXISTS steno_division VARCHAR(20) NULL;

ALTER TABLE sections
    DROP CONSTRAINT IF EXISTS chk_sections_steno_division;

ALTER TABLE sections
    ADD CONSTRAINT chk_sections_steno_division
    CHECK (steno_division IS NULL OR steno_division IN ('CIVIL', 'CRIME'));

-- 2. Add movement purpose for Steno return to concerned Bench Clerk
INSERT INTO movement_purposes (purpose_code, purpose_name, requires_expected_return)
VALUES ('STENO_RETURN', 'Steno Return to Bench Clerk', FALSE)
ON CONFLICT (purpose_code) DO NOTHING;

-- 3. Add same-court Steno division workflow rules (preserves existing BENCH_TO_STENO row)
INSERT INTO workflow_rules (
    rule_code, source_section_type_id, destination_section_type_id, purpose_id,
    requires_same_court, requires_authorisation_ref, notes
)
SELECT
    v.rule_code, src.section_type_id, dst.section_type_id, p.purpose_id,
    v.requires_same_court, v.requires_authorisation_ref, v.notes
FROM (
    VALUES
        ('BENCH_TO_STENO_CIVIL', 'BENCH_CLERK', 'STENO',       'STENO_PROCESSING', TRUE, FALSE, 'Bench Clerk temporarily issues a case bundle to same-court Civil Steno (Civil Judgement).'),
        ('BENCH_TO_STENO_CRIME', 'BENCH_CLERK', 'STENO',       'STENO_PROCESSING', TRUE, FALSE, 'Bench Clerk temporarily issues a case bundle to same-court Crime Steno (Criminal Questioning / Judgement).'),
        ('STENO_CIVIL_TO_BENCH', 'STENO',       'BENCH_CLERK', 'STENO_RETURN',     TRUE, FALSE, 'Civil Steno returns a physical case bundle to its concerned Bench Clerk.'),
        ('STENO_CRIME_TO_BENCH', 'STENO',       'BENCH_CLERK', 'STENO_RETURN',     TRUE, FALSE, 'Crime Steno returns a physical case bundle to its concerned Bench Clerk.')
) AS v(rule_code, src_code, dst_code, purpose_code, requires_same_court, requires_authorisation_ref, notes)
JOIN section_types src ON src.type_code = v.src_code
JOIN section_types dst ON dst.type_code = v.dst_code
JOIN movement_purposes p ON p.purpose_code = v.purpose_code
ON CONFLICT (rule_code) DO NOTHING;
