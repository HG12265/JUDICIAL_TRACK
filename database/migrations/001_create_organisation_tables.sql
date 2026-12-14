-- Migration 001: Organisational Hierarchy Tables
-- Supports District Administration -> Court (33 configurable courts) -> Section -> Physical Work Table.
-- Enforces the single district-level Common Filing Section (court_id IS NULL) and strict court-section-table integrity.

CREATE TABLE IF NOT EXISTS courts (
    court_id       SMALLSERIAL PRIMARY KEY,
    court_code     VARCHAR(30)  NOT NULL UNIQUE,
    court_name     VARCHAR(150) NOT NULL UNIQUE,
    court_category VARCHAR(50)  NOT NULL DEFAULT 'DISTRICT_COURT',
    display_order  SMALLINT     NOT NULL CHECK (display_order BETWEEN 1 AND 100),
    is_active      BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at     TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS section_types (
    section_type_id SMALLSERIAL PRIMARY KEY,
    type_code       VARCHAR(50)  NOT NULL UNIQUE,
    type_name       VARCHAR(100) NOT NULL UNIQUE,
    scope_level     VARCHAR(20)  NOT NULL CHECK (scope_level IN ('DISTRICT', 'COURT')),
    is_central_hub  BOOLEAN      NOT NULL DEFAULT FALSE,
    description     TEXT         NULL,
    is_active       BOOLEAN      NOT NULL DEFAULT TRUE,
    UNIQUE (section_type_id, scope_level)
);

CREATE TABLE IF NOT EXISTS sections (
    section_id      BIGSERIAL PRIMARY KEY,
    section_type_id SMALLINT    NOT NULL,
    court_id        SMALLINT    NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    section_code    VARCHAR(50) NOT NULL UNIQUE,
    section_name    VARCHAR(120) NOT NULL,
    scope_level     VARCHAR(20) NOT NULL CHECK (scope_level IN ('DISTRICT', 'COURT')),
    scope_court_key VARCHAR(20) GENERATED ALWAYS AS (COALESCE(court_id::TEXT, 'DISTRICT')) STORED,
    is_active       BOOLEAN     NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_sections_type_scope
        FOREIGN KEY (section_type_id, scope_level)
        REFERENCES section_types(section_type_id, scope_level)
        ON DELETE RESTRICT,
    CONSTRAINT chk_sections_scope_court_consistency
        CHECK (
            (scope_level = 'DISTRICT' AND court_id IS NULL)
            OR (scope_level = 'COURT' AND court_id IS NOT NULL)
        ),
    CONSTRAINT uq_sections_id_scope_key UNIQUE (section_id, scope_court_key)
);

-- Enforce a single district-level section per district-scoped section type (e.g., Common Filing Section)
CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_single_district_type
    ON sections (section_type_id)
    WHERE scope_level = 'DISTRICT';

-- Prevent duplicate section codes/names within the same court
CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_court_name
    ON sections (court_id, section_name)
    WHERE court_id IS NOT NULL;

-- Optional sub-units within a section (e.g., Steno Section specializations: Civil - Judgement, Crime - Questioning, Crime - Judgement)
CREATE TABLE IF NOT EXISTS section_sub_units (
    sub_unit_id   BIGSERIAL PRIMARY KEY,
    section_id    BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    sub_unit_code VARCHAR(50)  NOT NULL,
    sub_unit_name VARCHAR(120) NOT NULL,
    is_active     BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_section_sub_units_code UNIQUE (section_id, sub_unit_code),
    CONSTRAINT uq_section_sub_units_id_section UNIQUE (sub_unit_id, section_id)
);

CREATE TABLE IF NOT EXISTS section_tables (
    table_id        BIGSERIAL PRIMARY KEY,
    section_id      BIGINT       NOT NULL,
    court_id        SMALLINT     NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    scope_court_key VARCHAR(20)  GENERATED ALWAYS AS (COALESCE(court_id::TEXT, 'DISTRICT')) STORED,
    sub_unit_id     BIGINT       NULL,
    table_code      VARCHAR(50)  NOT NULL,
    table_name      VARCHAR(120) NOT NULL,
    is_active       BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_section_tables_section_scope
        FOREIGN KEY (section_id, scope_court_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_section_tables_sub_unit
        FOREIGN KEY (sub_unit_id, section_id)
        REFERENCES section_sub_units(sub_unit_id, section_id)
        ON DELETE RESTRICT,
    CONSTRAINT uq_section_tables_section_code UNIQUE (section_id, table_code),
    CONSTRAINT uq_section_tables_hierarchy UNIQUE (table_id, section_id, scope_court_key)
);
