-- ============================================================================
-- Migration: 024_remove_steno_divisions.sql
-- Purpose:   Simplify Steno Section — remove Civil / Crime division split.
--            Steno Section is a single plain court-level section type with no
--            further divisions, using unified BENCH_TO_STENO and STENO_TO_BENCH
--            same-court physical bundle movement rules.
-- Policy:    - Strictly non-destructive to historical movement/audit data.
--            - Never modifies previously applied migrations (001–023).
-- ============================================================================

-- 1. Ensure unified STENO_TO_BENCH rule exists alongside existing BENCH_TO_STENO
INSERT INTO workflow_rules (
    rule_code, source_section_type_id, destination_section_type_id, purpose_id,
    requires_same_court, requires_authorisation_ref, notes
)
SELECT
    'STENO_TO_BENCH', src.section_type_id, dst.section_type_id, p.purpose_id,
    TRUE, FALSE, 'Steno Section returns a physical case bundle to its concerned Bench Clerk.'
FROM section_types src
JOIN section_types dst ON dst.type_code = 'BENCH_CLERK'
JOIN movement_purposes p ON p.purpose_code = 'STENO_RETURN'
WHERE src.type_code = 'STENO'
ON CONFLICT (rule_code) DO UPDATE
    SET is_active = TRUE,
        requires_same_court = TRUE;

-- 2. Ensure unified BENCH_TO_STENO rule is active
UPDATE workflow_rules
SET is_active = TRUE,
    requires_same_court = TRUE
WHERE rule_code = 'BENCH_TO_STENO';

-- 3. Deactivate division-specific Steno workflow rules
UPDATE workflow_rules
SET is_active = FALSE
WHERE rule_code IN (
    'BENCH_TO_STENO_CIVIL',
    'BENCH_TO_STENO_CRIME',
    'STENO_CIVIL_TO_BENCH',
    'STENO_CRIME_TO_BENCH'
);

-- 4. Remove obsolete steno_division constraint and column from sections
ALTER TABLE sections
    DROP CONSTRAINT IF EXISTS chk_sections_steno_division;

ALTER TABLE sections
    DROP COLUMN IF EXISTS steno_division;
