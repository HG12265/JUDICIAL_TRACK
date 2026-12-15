-- Migration 014: Phase 06 Bundle & Document QR Scope, Print Event Kinds, Label Affixation Confirmation & Protection
-- Non-destructive extensions to existing qr_codes and qr_print_history tables.

ALTER TABLE qr_codes
    ADD COLUMN IF NOT EXISTS issued_section_id BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS issued_table_id   BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS label_affixed     BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS label_affixed_by  BIGINT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS label_affixed_at  TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS label_affix_notes VARCHAR(255) NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_qr_codes_label_affix_consistency'
          AND conrelid = 'qr_codes'::regclass
    ) THEN
        ALTER TABLE qr_codes
            ADD CONSTRAINT chk_qr_codes_label_affix_consistency CHECK (
                (label_affixed = FALSE AND label_affixed_by IS NULL AND label_affixed_at IS NULL)
                OR
                (label_affixed = TRUE AND label_affixed_by IS NOT NULL AND label_affixed_at IS NOT NULL)
            );
    END IF;
END;
$$;

CREATE INDEX IF NOT EXISTS idx_qr_codes_issued_section
    ON qr_codes (issued_section_id, issued_at DESC)
    WHERE issued_section_id IS NOT NULL;

ALTER TABLE qr_print_history
    ADD COLUMN IF NOT EXISTS event_kind  VARCHAR(30) NOT NULL DEFAULT 'PRINT_REQUESTED',
    ADD COLUMN IF NOT EXISTS scope_label VARCHAR(120) NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_qr_print_history_event_kind'
          AND conrelid = 'qr_print_history'::regclass
    ) THEN
        ALTER TABLE qr_print_history
            ADD CONSTRAINT chk_qr_print_history_event_kind
                CHECK (event_kind IN ('PRINT_REQUESTED', 'REPRINT_REQUESTED', 'LABEL_AFFIXED_CONFIRMED'));
    END IF;
END;
$$;

CREATE INDEX IF NOT EXISTS idx_qr_print_history_qr_time
    ON qr_print_history (qr_id, printed_at DESC);

DROP TRIGGER IF EXISTS trg_qr_codes_no_delete ON qr_codes;
CREATE TRIGGER trg_qr_codes_no_delete
    BEFORE DELETE ON qr_codes
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

DROP TRIGGER IF EXISTS trg_qr_print_history_immutable ON qr_print_history;
CREATE TRIGGER trg_qr_print_history_immutable
    BEFORE UPDATE OR DELETE ON qr_print_history
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();
