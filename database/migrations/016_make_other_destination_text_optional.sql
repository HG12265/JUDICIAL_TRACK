-- Migration 016: Allow optional custom destination text for OTHER external dispatches
-- Keeps rejection of non-null blank/whitespace strings while allowing NULL when Specify Destination is omitted.

ALTER TABLE movements
    DROP CONSTRAINT IF EXISTS chk_movements_destination_type;

ALTER TABLE movements
    ADD CONSTRAINT chk_movements_destination_type
        CHECK (
            (
                destination_type = 'INTERNAL'
                AND destination_section_id IS NOT NULL
                AND other_destination_text IS NULL
            )
            OR (
                destination_type = 'OTHER'
                AND destination_court_id IS NULL
                AND destination_section_id IS NULL
                AND destination_table_id IS NULL
                AND (other_destination_text IS NULL OR length(btrim(other_destination_text)) > 0)
            )
        );
