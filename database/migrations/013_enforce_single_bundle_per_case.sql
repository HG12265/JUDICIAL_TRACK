-- Migration 013: Enforce Strictly One Physical Case Bundle Per Case
-- Business Rule:
--   ONE CASE = ONE PHYSICAL BUNDLE = ONE UNIQUE BUNDLE QR CODE.
--   Removes obsolete volume_number column/constraints and adds UNIQUE (case_id) on case_bundles.

DO $$
DECLARE
    multi_bundle_cases INTEGER;
BEGIN
    SELECT COUNT(*) INTO multi_bundle_cases
    FROM (
        SELECT case_id
        FROM case_bundles
        GROUP BY case_id
        HAVING COUNT(*) > 1
    ) AS conflicts;

    IF multi_bundle_cases > 0 THEN
        RAISE EXCEPTION 'Cannot enforce one bundle per case: % case(s) currently have multiple bundles. Reconcile explicitly first.', multi_bundle_cases
            USING ERRCODE = '23505';
    END IF;
END;
$$;

ALTER TABLE case_bundles
    DROP CONSTRAINT IF EXISTS uq_case_bundles_case_volume,
    DROP CONSTRAINT IF EXISTS case_bundles_volume_number_check,
    DROP COLUMN IF EXISTS volume_number;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'uq_case_bundles_one_bundle_per_case'
          AND conrelid = 'case_bundles'::regclass
    ) THEN
        ALTER TABLE case_bundles
            ADD CONSTRAINT uq_case_bundles_one_bundle_per_case UNIQUE (case_id);
    END IF;
END;
$$;
