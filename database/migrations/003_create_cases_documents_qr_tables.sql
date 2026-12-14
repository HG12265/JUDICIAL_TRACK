-- Migration 003: Tracked Entity Supertype, Cases, Bundles, Documents, Copies, Index Versions & QR Registry
-- Eliminates unenforced polymorphic foreign keys using tracked_entities supertype/subtype constraints.

CREATE TABLE IF NOT EXISTS tracked_entities (
    tracked_entity_id BIGSERIAL PRIMARY KEY,
    entity_kind       VARCHAR(30) NOT NULL
        CHECK (entity_kind IN ('CASE_BUNDLE', 'DOCUMENT', 'DOCUMENT_COPY', 'CASE_PROPERTY', 'STORAGE_LOCATION')),
    created_at        TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_tracked_entities_id_kind UNIQUE (tracked_entity_id, entity_kind)
);

CREATE TABLE IF NOT EXISTS case_statuses (
    status_code   VARCHAR(40) PRIMARY KEY,
    status_name   VARCHAR(80) NOT NULL UNIQUE,
    is_terminal   BOOLEAN     NOT NULL DEFAULT FALSE,
    display_order SMALLINT    NOT NULL
);

CREATE TABLE IF NOT EXISTS cases (
    case_id               BIGSERIAL PRIMARY KEY,
    temporary_case_number VARCHAR(80)  NOT NULL UNIQUE,
    permanent_case_number VARCHAR(80)  NULL,
    permanent_number_year SMALLINT     NULL,
    case_type             VARCHAR(60)  NOT NULL,
    case_title            VARCHAR(255) NOT NULL,
    filing_date           DATE         NOT NULL,
    original_court_id     SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    current_court_id      SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    case_status_code      VARCHAR(40)  NOT NULL REFERENCES case_statuses(status_code) ON DELETE RESTRICT,
    filing_staff_id       BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    verified_by_staff_id  BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    verified_at           TIMESTAMPTZ  NULL,
    disposal_date         DATE         NULL,
    disposal_summary      TEXT         NULL,
    created_by            BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    updated_by            BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at            TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at            TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_cases_disposal_dates
        CHECK (disposal_date IS NULL OR disposal_date >= filing_date),
    CONSTRAINT chk_cases_perm_num_nonempty
        CHECK (permanent_case_number IS NULL OR length(btrim(permanent_case_number)) > 0)
);

-- Permanent case number is scoped by originating court so inter-court transfers preserve the permanent number without collision
CREATE UNIQUE INDEX IF NOT EXISTS uq_cases_original_court_perm_number
    ON cases (original_court_id, permanent_case_number)
    WHERE permanent_case_number IS NOT NULL;

CREATE TABLE IF NOT EXISTS case_bundles (
    bundle_id                  BIGSERIAL PRIMARY KEY,
    tracked_entity_id          BIGINT       NOT NULL UNIQUE,
    entity_kind                VARCHAR(30)  NOT NULL DEFAULT 'CASE_BUNDLE' CHECK (entity_kind = 'CASE_BUNDLE'),
    case_id                    BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_reference_number    VARCHAR(100) NOT NULL UNIQUE,
    volume_number              SMALLINT     NOT NULL DEFAULT 1 CHECK (volume_number >= 1),
    bundle_registration_date   DATE         NOT NULL,
    responsible_court_id       SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    current_section_id         BIGINT       NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    current_table_id           BIGINT       NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    current_custodian_staff_id BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    current_movement_status    VARCHAR(30)  NOT NULL DEFAULT 'REGISTERED',
    last_verified_at           TIMESTAMPTZ  NULL,
    physical_storage_summary   VARCHAR(255) NULL,
    created_by                 BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    updated_by                 BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at                 TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at                 TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_case_bundles_tracked_entity
        FOREIGN KEY (tracked_entity_id, entity_kind)
        REFERENCES tracked_entities(tracked_entity_id, entity_kind)
        ON DELETE RESTRICT,
    CONSTRAINT uq_case_bundles_case_volume UNIQUE (case_id, volume_number),
    CONSTRAINT uq_case_bundles_id_case UNIQUE (bundle_id, case_id)
);

CREATE TABLE IF NOT EXISTS document_types (
    document_type_id SMALLSERIAL PRIMARY KEY,
    type_code        VARCHAR(50)  NOT NULL UNIQUE,
    type_name        VARCHAR(120) NOT NULL UNIQUE,
    description      TEXT         NULL,
    is_active        BOOLEAN      NOT NULL DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS documents (
    document_id                BIGSERIAL PRIMARY KEY,
    tracked_entity_id          BIGINT       NOT NULL UNIQUE,
    entity_kind                VARCHAR(30)  NOT NULL DEFAULT 'DOCUMENT' CHECK (entity_kind = 'DOCUMENT'),
    case_id                    BIGINT       NOT NULL,
    bundle_id                  BIGINT       NOT NULL,
    document_type_id           SMALLINT     NOT NULL REFERENCES document_types(document_type_id) ON DELETE RESTRICT,
    document_title             VARCHAR(255) NOT NULL,
    document_description       TEXT         NULL,
    page_count                 INTEGER      NULL CHECK (page_count IS NULL OR page_count > 0),
    bundle_order_index         INTEGER      NOT NULL CHECK (bundle_order_index > 0),
    registration_date          DATE         NOT NULL,
    physical_presence_status   VARCHAR(30)  NOT NULL DEFAULT 'IN_BUNDLE'
        CHECK (physical_presence_status IN ('IN_BUNDLE', 'DETACHED_IN_TRANSIT', 'DETACHED_AT_SECTION', 'RETURNED_TO_BUNDLE', 'ARCHIVED', 'MISSING_REPORTED')),
    current_section_id         BIGINT       NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    current_table_id           BIGINT       NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    current_custodian_staff_id BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    current_movement_status    VARCHAR(30)  NOT NULL DEFAULT 'REGISTERED',
    last_verified_at           TIMESTAMPTZ  NULL,
    created_by                 BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    updated_by                 BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at                 TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at                 TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_documents_tracked_entity
        FOREIGN KEY (tracked_entity_id, entity_kind)
        REFERENCES tracked_entities(tracked_entity_id, entity_kind)
        ON DELETE RESTRICT,
    CONSTRAINT fk_documents_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT uq_documents_bundle_order UNIQUE (bundle_id, bundle_order_index)
);

CREATE TABLE IF NOT EXISTS document_copies (
    copy_id               BIGSERIAL PRIMARY KEY,
    tracked_entity_id     BIGINT       NOT NULL UNIQUE,
    entity_kind           VARCHAR(30)  NOT NULL DEFAULT 'DOCUMENT_COPY' CHECK (entity_kind = 'DOCUMENT_COPY'),
    original_document_id  BIGINT       NOT NULL REFERENCES documents(document_id) ON DELETE RESTRICT,
    copy_reference_number VARCHAR(100) NOT NULL UNIQUE,
    copy_purpose          VARCHAR(120) NOT NULL,
    copy_status           VARCHAR(30)  NOT NULL DEFAULT 'REQUESTED'
        CHECK (copy_status IN ('REQUESTED', 'IN_PREPARATION', 'READY', 'ISSUED', 'RETURNED', 'CANCELLED')),
    prepared_by_staff_id  BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    issued_at             TIMESTAMPTZ  NULL,
    created_by            BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at            TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_document_copies_tracked_entity
        FOREIGN KEY (tracked_entity_id, entity_kind)
        REFERENCES tracked_entities(tracked_entity_id, entity_kind)
        ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS document_index_versions (
    index_version_id BIGSERIAL PRIMARY KEY,
    bundle_id        BIGINT       NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    version_number   INTEGER      NOT NULL CHECK (version_number >= 1),
    change_reason    VARCHAR(255) NOT NULL,
    is_current       BOOLEAN      NOT NULL DEFAULT TRUE,
    created_by       BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at       TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_doc_index_bundle_version UNIQUE (bundle_id, version_number)
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_doc_index_single_current
    ON document_index_versions (bundle_id)
    WHERE is_current = TRUE;

CREATE TABLE IF NOT EXISTS document_index_entries (
    index_entry_id   BIGSERIAL PRIMARY KEY,
    index_version_id BIGINT       NOT NULL REFERENCES document_index_versions(index_version_id) ON DELETE RESTRICT,
    document_id      BIGINT       NOT NULL REFERENCES documents(document_id) ON DELETE RESTRICT,
    sequence_no      INTEGER      NOT NULL CHECK (sequence_no > 0),
    page_range_label VARCHAR(50)  NULL,
    entry_notes      VARCHAR(255) NULL,
    CONSTRAINT uq_doc_index_entries_seq UNIQUE (index_version_id, sequence_no),
    CONSTRAINT uq_doc_index_entries_doc UNIQUE (index_version_id, document_id)
);

CREATE TABLE IF NOT EXISTS qr_codes (
    qr_id               BIGSERIAL PRIMARY KEY,
    tracked_entity_id   BIGINT       NOT NULL REFERENCES tracked_entities(tracked_entity_id) ON DELETE RESTRICT,
    qr_token            VARCHAR(128) NOT NULL UNIQUE,
    qr_status           VARCHAR(20)  NOT NULL DEFAULT 'ACTIVE'
        CHECK (qr_status IN ('ACTIVE', 'INACTIVE', 'SUPERSEDED', 'REVOKED')),
    issued_by           BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    issued_at           TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    deactivated_at      TIMESTAMPTZ  NULL,
    deactivation_reason VARCHAR(255) NULL,
    CONSTRAINT chk_qr_token_nonempty CHECK (length(btrim(qr_token)) >= 16)
);

-- Enforce one active QR token per tracked entity at any given time
CREATE UNIQUE INDEX IF NOT EXISTS uq_qr_codes_active_entity
    ON qr_codes (tracked_entity_id)
    WHERE qr_status = 'ACTIVE';

CREATE TABLE IF NOT EXISTS qr_print_history (
    print_id       BIGSERIAL PRIMARY KEY,
    qr_id          BIGINT       NOT NULL REFERENCES qr_codes(qr_id) ON DELETE RESTRICT,
    print_sequence INTEGER      NOT NULL CHECK (print_sequence >= 1),
    print_reason   VARCHAR(150) NOT NULL,
    printed_by     BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    printed_at     TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_qr_print_seq UNIQUE (qr_id, print_sequence)
);
