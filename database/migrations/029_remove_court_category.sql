-- Migration 029: Remove legacy courts.court_category column (UI Phase 04.1)
-- Preserves all historical court_category values in an archival table before dropping
-- the active column. Idempotent and forward-only; never uses DROP CASCADE.

CREATE TABLE IF NOT EXISTS court_category_archive (
    court_id       SMALLINT    PRIMARY KEY,
    court_code     VARCHAR(30) NOT NULL,
    court_name     VARCHAR(150) NOT NULL,
    court_category VARCHAR(50) NOT NULL,
    archived_at    TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

COMMENT ON TABLE court_category_archive IS
    'Read-only archival snapshot of legacy courts.court_category values removed by Migration 029.';

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = 'public'
          AND table_name = 'courts'
          AND column_name = 'court_category'
    ) THEN
        INSERT INTO court_category_archive (court_id, court_code, court_name, court_category)
        SELECT court_id, court_code, court_name, court_category
        FROM courts
        ON CONFLICT (court_id) DO NOTHING;

        ALTER TABLE courts DROP COLUMN court_category;
    END IF;
END $$;
