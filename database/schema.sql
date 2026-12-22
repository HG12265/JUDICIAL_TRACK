-- JUDICIAL TRACK — Consolidated PostgreSQL Schema (Phases 02–06)
-- Generated directly from database/migrations/001..008 and 010..014.
-- Do not run destructively on an active operational database.

CREATE TABLE IF NOT EXISTS schema_migrations (
    migration_id SMALLSERIAL PRIMARY KEY,
    version      VARCHAR(100) NOT NULL UNIQUE,
    checksum     CHAR(64)     NOT NULL,
    applied_at   TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

-- =========================================================================
-- Source: 001_create_organisation_tables.sql
-- =========================================================================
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


-- =========================================================================
-- Source: 002_create_auth_rbac_tables.sql
-- =========================================================================
-- Migration 002: Staff, User Accounts, RBAC & Login History Tables
-- Enforces individual employee accounts, hashed passwords, strict organisational scoping, and auditability.

CREATE TABLE IF NOT EXISTS staff (
    staff_id       BIGSERIAL PRIMARY KEY,
    employee_code  VARCHAR(50)  NOT NULL UNIQUE,
    full_name      VARCHAR(150) NOT NULL,
    designation    VARCHAR(120) NOT NULL,
    official_email VARCHAR(180) NULL UNIQUE,
    official_phone VARCHAR(30)  NULL,
    is_active      BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at     TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS users (
    user_id               BIGSERIAL PRIMARY KEY,
    staff_id              BIGINT       NOT NULL UNIQUE REFERENCES staff(staff_id) ON DELETE RESTRICT,
    username              VARCHAR(80)  NOT NULL UNIQUE,
    password_hash         VARCHAR(255) NOT NULL CHECK (length(password_hash) >= 60),
    account_status        VARCHAR(30)  NOT NULL DEFAULT 'PENDING_ACTIVATION'
        CHECK (account_status IN ('PENDING_ACTIVATION', 'ACTIVE', 'LOCKED', 'SUSPENDED', 'DEACTIVATED')),
    must_change_password  BOOLEAN      NOT NULL DEFAULT TRUE,
    failed_login_attempts SMALLINT     NOT NULL DEFAULT 0 CHECK (failed_login_attempts >= 0),
    locked_until          TIMESTAMPTZ  NULL,
    last_login_at         TIMESTAMPTZ  NULL,
    created_at            TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at            TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS roles (
    role_id         SMALLSERIAL PRIMARY KEY,
    role_code       VARCHAR(50)  NOT NULL UNIQUE,
    role_name       VARCHAR(100) NOT NULL UNIQUE,
    hierarchy_level SMALLINT     NOT NULL CHECK (hierarchy_level BETWEEN 1 AND 10),
    scope_type      VARCHAR(20)  NOT NULL
        CHECK (scope_type IN ('DISTRICT', 'COURT', 'SECTION', 'TABLE', 'COMMON_FILING')),
    description     TEXT         NULL,
    is_active       BOOLEAN      NOT NULL DEFAULT TRUE,
    CONSTRAINT uq_roles_id_scope UNIQUE (role_id, scope_type)
);

CREATE TABLE IF NOT EXISTS permissions (
    permission_id   SMALLSERIAL PRIMARY KEY,
    permission_code VARCHAR(80) NOT NULL UNIQUE,
    module_code     VARCHAR(50) NOT NULL,
    description     TEXT        NOT NULL
);

CREATE TABLE IF NOT EXISTS role_permissions (
    role_id       SMALLINT    NOT NULL REFERENCES roles(role_id) ON DELETE RESTRICT,
    permission_id SMALLINT    NOT NULL REFERENCES permissions(permission_id) ON DELETE RESTRICT,
    granted_at    TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (role_id, permission_id)
);

CREATE TABLE IF NOT EXISTS user_assignments (
    assignment_id    BIGSERIAL PRIMARY KEY,
    user_id          BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    role_id          SMALLINT    NOT NULL,
    assignment_scope VARCHAR(20) NOT NULL
        CHECK (assignment_scope IN ('DISTRICT', 'COURT', 'SECTION', 'TABLE', 'COMMON_FILING')),
    court_id         SMALLINT    NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    section_id       BIGINT      NULL,
    table_id         BIGINT      NULL,
    scope_court_key  VARCHAR(20) GENERATED ALWAYS AS (COALESCE(court_id::TEXT, 'DISTRICT')) STORED,
    is_primary       BOOLEAN     NOT NULL DEFAULT FALSE,
    is_active        BOOLEAN     NOT NULL DEFAULT TRUE,
    effective_from   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    effective_until  TIMESTAMPTZ NULL,
    assigned_by      BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at       TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_user_assignments_role_scope
        FOREIGN KEY (role_id, assignment_scope)
        REFERENCES roles(role_id, scope_type)
        ON DELETE RESTRICT,
    CONSTRAINT fk_user_assignments_section_scope
        FOREIGN KEY (section_id, scope_court_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_user_assignments_table_hierarchy
        FOREIGN KEY (table_id, section_id, scope_court_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT chk_user_assignments_scope_columns
        CHECK (
            (assignment_scope = 'DISTRICT'      AND court_id IS NULL     AND section_id IS NULL     AND table_id IS NULL)
            OR (assignment_scope = 'COURT'      AND court_id IS NOT NULL AND section_id IS NULL     AND table_id IS NULL)
            OR (assignment_scope = 'SECTION'    AND court_id IS NOT NULL AND section_id IS NOT NULL AND table_id IS NULL)
            OR (assignment_scope = 'TABLE'      AND section_id IS NOT NULL AND table_id IS NOT NULL)
            OR (assignment_scope = 'COMMON_FILING' AND court_id IS NULL  AND section_id IS NOT NULL)
        ),
    CONSTRAINT chk_user_assignments_dates
        CHECK (effective_until IS NULL OR effective_until >= effective_from)
);

CREATE TABLE IF NOT EXISTS login_history (
    login_event_id     BIGSERIAL PRIMARY KEY,
    user_id            BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    attempted_username VARCHAR(80)  NOT NULL,
    event_outcome      VARCHAR(30)  NOT NULL
        CHECK (event_outcome IN ('SUCCESS', 'INVALID_CREDENTIALS', 'ACCOUNT_LOCKED', 'ACCOUNT_INACTIVE', 'LOGOUT')),
    source_ip          INET         NULL,
    user_agent         VARCHAR(512) NULL,
    occurred_at        TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);


-- =========================================================================
-- Source: 003_create_cases_documents_qr_tables.sql
-- =========================================================================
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


-- =========================================================================
-- Source: 004_create_tracking_movement_tables.sql
-- =========================================================================
-- Migration 004: Dispatch, Receipt Acknowledgement, Custody History, Workflow Rules & Inter-Court Transfers
-- Enforces separated Dispatch and Receipt, Other destination text validation, and concurrent active transit protection.

CREATE TABLE IF NOT EXISTS movement_statuses (
    status_code       VARCHAR(30) PRIMARY KEY,
    status_name       VARCHAR(80) NOT NULL UNIQUE,
    is_active_transit BOOLEAN     NOT NULL DEFAULT FALSE,
    is_terminal       BOOLEAN     NOT NULL DEFAULT FALSE
);

CREATE TABLE IF NOT EXISTS movement_purposes (
    purpose_id              SMALLSERIAL PRIMARY KEY,
    purpose_code            VARCHAR(50)  NOT NULL UNIQUE,
    purpose_name            VARCHAR(120) NOT NULL UNIQUE,
    requires_expected_return BOOLEAN     NOT NULL DEFAULT FALSE,
    is_active               BOOLEAN      NOT NULL DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS workflow_rules (
    rule_id                    SMALLSERIAL PRIMARY KEY,
    rule_code                  VARCHAR(60) NOT NULL UNIQUE,
    source_section_type_id     SMALLINT    NOT NULL REFERENCES section_types(section_type_id) ON DELETE RESTRICT,
    destination_section_type_id SMALLINT   NOT NULL REFERENCES section_types(section_type_id) ON DELETE RESTRICT,
    purpose_id                 SMALLINT    NOT NULL REFERENCES movement_purposes(purpose_id) ON DELETE RESTRICT,
    requires_same_court        BOOLEAN     NOT NULL DEFAULT TRUE,
    requires_authorisation_ref BOOLEAN     NOT NULL DEFAULT FALSE,
    is_active                  BOOLEAN     NOT NULL DEFAULT TRUE,
    notes                      TEXT        NULL
);

CREATE TABLE IF NOT EXISTS movements (
    movement_id                  BIGSERIAL PRIMARY KEY,
    tracked_entity_id            BIGINT       NOT NULL REFERENCES tracked_entities(tracked_entity_id) ON DELETE RESTRICT,
    purpose_id                   SMALLINT     NOT NULL REFERENCES movement_purposes(purpose_id) ON DELETE RESTRICT,
    movement_status_code         VARCHAR(30)  NOT NULL REFERENCES movement_statuses(status_code) ON DELETE RESTRICT,
    source_court_id              SMALLINT     NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    source_section_id            BIGINT       NOT NULL,
    source_table_id              BIGINT       NULL,
    source_scope_key             VARCHAR(20)  GENERATED ALWAYS AS (COALESCE(source_court_id::TEXT, 'DISTRICT')) STORED,
    dispatching_staff_id         BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    dispatched_by_user_id        BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    dispatched_at                TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    destination_type             VARCHAR(20)  NOT NULL CHECK (destination_type IN ('INTERNAL', 'OTHER')),
    destination_court_id         SMALLINT     NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    destination_section_id       BIGINT       NULL,
    destination_table_id         BIGINT       NULL,
    destination_scope_key        VARCHAR(20)  GENERATED ALWAYS AS (COALESCE(destination_court_id::TEXT, 'DISTRICT')) STORED,
    other_destination_text       VARCHAR(255) NULL,
    intended_recipient_staff_id  BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    intended_recipient_name      VARCHAR(150) NULL,
    authorisation_reference      VARCHAR(120) NULL,
    expected_return_date         DATE         NULL,
    actual_return_at             TIMESTAMPTZ  NULL,
    dispatch_remarks             TEXT         NULL,
    created_at                   TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_movements_source_section
        FOREIGN KEY (source_section_id, source_scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_movements_source_table
        FOREIGN KEY (source_table_id, source_section_id, source_scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_movements_dest_section
        FOREIGN KEY (destination_section_id, destination_scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_movements_dest_table
        FOREIGN KEY (destination_table_id, destination_section_id, destination_scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT chk_movements_destination_type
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
                AND other_destination_text IS NOT NULL
                AND length(btrim(other_destination_text)) > 0
            )
        )
);

-- Prevent concurrent active movements (In Transit / Dispatched External) for the same tracked entity
CREATE UNIQUE INDEX IF NOT EXISTS uq_movements_single_active_per_entity
    ON movements (tracked_entity_id)
    WHERE movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL');

CREATE TABLE IF NOT EXISTS movement_receipts (
    receipt_id               BIGSERIAL PRIMARY KEY,
    movement_id              BIGINT      NOT NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    receipt_channel          VARCHAR(30) NOT NULL DEFAULT 'INTERNAL_QR_SCAN'
        CHECK (receipt_channel IN ('INTERNAL_QR_SCAN', 'EXTERNAL_RETURN_CONFIRMATION')),
    receiving_court_id       SMALLINT    NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    receiving_section_id     BIGINT      NULL,
    receiving_table_id       BIGINT      NULL,
    receiving_scope_key      VARCHAR(20) GENERATED ALWAYS AS (COALESCE(receiving_court_id::TEXT, 'DISTRICT')) STORED,
    receiving_staff_id       BIGINT      NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    acknowledged_by_user_id  BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    received_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    condition_notes          TEXT        NULL,
    CONSTRAINT fk_receipts_section
        FOREIGN KEY (receiving_section_id, receiving_scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_receipts_table
        FOREIGN KEY (receiving_table_id, receiving_section_id, receiving_scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT chk_receipts_channel_requirements
        CHECK (
            (receipt_channel = 'INTERNAL_QR_SCAN' AND receiving_section_id IS NOT NULL AND receiving_staff_id IS NOT NULL)
            OR (receipt_channel = 'EXTERNAL_RETURN_CONFIRMATION')
        )
);

CREATE TABLE IF NOT EXISTS custody_history (
    custody_event_id    BIGSERIAL PRIMARY KEY,
    tracked_entity_id   BIGINT      NOT NULL REFERENCES tracked_entities(tracked_entity_id) ON DELETE RESTRICT,
    movement_id         BIGINT      NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    receipt_id          BIGINT      NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    event_type          VARCHAR(40) NOT NULL
        CHECK (event_type IN (
            'INITIAL_REGISTRATION',
            'RECEIPT_ACKNOWLEDGED',
            'RETURN_VERIFIED',
            'STORAGE_ASSIGNED',
            'STORAGE_RETRIEVED',
            'INTER_COURT_TRANSFER_ACCEPTED'
        )),
    custody_court_id    SMALLINT    NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    custody_section_id  BIGINT      NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    custody_table_id    BIGINT      NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    custodian_staff_id  BIGINT      NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    verified_by_user_id BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    verified_at         TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    notes               TEXT        NULL
);

CREATE TABLE IF NOT EXISTS court_transfers (
    transfer_id                  BIGSERIAL PRIMARY KEY,
    case_id                      BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    from_court_id                SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    to_court_id                  SMALLINT     NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    sending_scrutiny_section_id  BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    receiving_scrutiny_section_id BIGINT      NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    movement_id                  BIGINT       NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    transfer_order_reference     VARCHAR(150) NULL,
    authorising_authority        VARCHAR(150) NULL,
    transfer_status              VARCHAR(40)  NOT NULL DEFAULT 'INITIATED'
        CHECK (transfer_status IN (
            'INITIATED', 'IN_TRANSIT_TO_SOURCE_SCRUTINY', 'READY_FOR_COURT_TRANSFER',
            'IN_TRANSIT_TO_DESTINATION_COURT', 'PENDING_TRANSFER_VERIFICATION',
            'DISCREPANCY_RECORDED', 'TRANSFER_VERIFIED', 'IN_TRANSIT_TO_BENCH_CLERK',
            'COMPLETED', 'IN_TRANSIT', 'ACKNOWLEDGED', 'REJECTED', 'CANCELLED'
        )),
    initiated_by_staff_id        BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    initiated_at                 TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    acknowledged_by_staff_id     BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    acknowledged_at              TIMESTAMPTZ  NULL,
    remarks                      TEXT         NULL,
    CONSTRAINT chk_court_transfers_distinct_courts CHECK (to_court_id IS NULL OR from_court_id <> to_court_id)
);
-- Phase 14 (025_phase14_intercourt_bundle_transfer.sql) extends court_transfers with
-- transfer_reference, bundle_id, transfer_reason, movement/receipt linkage, verification &
-- completion timestamps, and adds immutable court_transfer_verifications,
-- court_transfer_document_checks, and court_transfer_discrepancies tables.


-- =========================================================================
-- Source: 005_create_special_workflows_tables.sql
-- =========================================================================
-- Migration 005: Miscellaneous Section & Special Judicial Workflows
-- Covers ADR (Mediation & Lok Adalat), Counsel/Third-Party Perusal, Send for Records, and PDJ/CJM Requests.

CREATE TABLE IF NOT EXISTS adr_referrals (
    adr_referral_id                  BIGSERIAL PRIMARY KEY,
    case_id                          BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    adr_forum                        VARCHAR(30)  NOT NULL CHECK (adr_forum IN ('MEDIATION', 'LOK_ADALAT')),
    referring_section_id             BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    referring_staff_id               BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    referral_date                    DATE         NOT NULL,
    initial_dispatch_movement_id     BIGINT       NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    settlement_hearing_date          DATE         NULL,
    full_bundle_dispatch_movement_id BIGINT       NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    return_movement_id               BIGINT       NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    adr_status                       VARCHAR(30)  NOT NULL DEFAULT 'REFERRED'
        CHECK (adr_status IN (
            'REFERRED',
            'PETITION_DISPATCHED',
            'SETTLEMENT_PENDING',
            'SETTLED',
            'UNSETTLED',
            'RETURNED_TO_BENCH_CLERK'
        )),
    authorised_outcome_summary       VARCHAR(255) NULL,
    created_by                       BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at                       TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at                       TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS adr_proceedings (
    adr_proceeding_id BIGSERIAL PRIMARY KEY,
    adr_referral_id   BIGINT      NOT NULL REFERENCES adr_referrals(adr_referral_id) ON DELETE RESTRICT,
    proceeding_date   DATE        NOT NULL,
    procedural_stage  VARCHAR(80) NOT NULL,
    next_hearing_date DATE        NULL,
    outcome_code      VARCHAR(40) NULL,
    recorded_by       BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at        TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Inspection events kept separate from physical custody movements
CREATE TABLE IF NOT EXISTS perusal_requests (
    perusal_id                  BIGSERIAL PRIMARY KEY,
    case_id                     BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    requester_type              VARCHAR(30)  NOT NULL CHECK (requester_type IN ('COUNSEL', 'PARTY_IN_PERSON', 'THIRD_PARTY')),
    requester_name              VARCHAR(150) NOT NULL,
    authorisation_reference     VARCHAR(120) NOT NULL,
    case_stage_at_request       VARCHAR(20)  NOT NULL CHECK (case_stage_at_request IN ('PENDING', 'DISPOSED')),
    handling_section_id         BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    responsible_staff_id        BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    requested_documents_summary TEXT         NOT NULL,
    perusal_status              VARCHAR(30)  NOT NULL DEFAULT 'REQUESTED'
        CHECK (perusal_status IN ('REQUESTED', 'APPROVED', 'IN_INSPECTION', 'COMPLETED', 'REJECTED')),
    inspection_completed_at     TIMESTAMPTZ  NULL,
    created_by                  BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at                  TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at                  TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

-- Temporary records requisition; does not transfer permanent case ownership
CREATE TABLE IF NOT EXISTS records_requisitions (
    requisition_id          BIGSERIAL PRIMARY KEY,
    requisition_reference   VARCHAR(120) NOT NULL UNIQUE,
    case_id                 BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    tracked_entity_id       BIGINT       NOT NULL REFERENCES tracked_entities(tracked_entity_id) ON DELETE RESTRICT,
    requesting_court_id     SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    owning_court_id         SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    processed_by_section_id BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    dispatch_movement_id    BIGINT       NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    return_movement_id      BIGINT       NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    expected_return_date    DATE         NULL,
    actual_return_date      DATE         NULL,
    requisition_status      VARCHAR(30)  NOT NULL DEFAULT 'REQUESTED'
        CHECK (requisition_status IN ('REQUESTED', 'DISPATCHED', 'RECEIVED_BY_REQUESTER', 'RETURN_IN_TRANSIT', 'RETURNED', 'CANCELLED')),
    created_by              BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at              TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at              TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_requisitions_distinct_courts CHECK (requesting_court_id <> owning_court_id)
);

-- PDJ & CJM Requests transmitted through Sheristadar; disciplinary requests carry restricted access flag
CREATE TABLE IF NOT EXISTS administrative_requests (
    admin_request_id                   BIGSERIAL PRIMARY KEY,
    request_reference                  VARCHAR(120) NOT NULL UNIQUE,
    requesting_authority               VARCHAR(20)  NOT NULL CHECK (requesting_authority IN ('PDJ', 'CJM')),
    request_category                   VARCHAR(40)  NOT NULL
        CHECK (request_category IN (
            'JUDICIAL_REQUIREMENT',
            'ADMINISTRATIVE_REQUIREMENT',
            'DAILY_PROCEEDINGS',
            'DAY_TO_DAY_PROCEEDINGS',
            'DISCIPLINARY_PROCEEDINGS'
        )),
    is_disciplinary_restricted         BOOLEAN      GENERATED ALWAYS AS (request_category = 'DISCIPLINARY_PROCEEDINGS') STORED,
    case_id                            BIGINT       NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    tracked_entity_id                  BIGINT       NULL REFERENCES tracked_entities(tracked_entity_id) ON DELETE RESTRICT,
    transmitting_sheristadar_section_id BIGINT      NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    movement_id                        BIGINT       NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    request_status                     VARCHAR(30)  NOT NULL DEFAULT 'OPEN'
        CHECK (request_status IN ('OPEN', 'TRANSMITTED', 'ACKNOWLEDGED', 'RETURNED', 'CLOSED')),
    subject_summary                    VARCHAR(255) NOT NULL,
    created_by                         BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at                         TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at                         TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);


-- =========================================================================
-- Source: 006_create_storage_property_tables.sql
-- =========================================================================
-- Migration 006: Physical Inventory, Record Storage & Case Property Management
-- Supports hierarchical QR-identifiable storage positions and independent property custody chains.

CREATE TABLE IF NOT EXISTS storage_rooms (
    room_id    BIGSERIAL PRIMARY KEY,
    court_id   SMALLINT     NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    section_id BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    room_code  VARCHAR(50)  NOT NULL UNIQUE,
    room_name  VARCHAR(120) NOT NULL,
    is_active  BOOLEAN      NOT NULL DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS storage_racks (
    rack_id    BIGSERIAL PRIMARY KEY,
    room_id    BIGINT       NOT NULL REFERENCES storage_rooms(room_id) ON DELETE RESTRICT,
    rack_code  VARCHAR(50)  NOT NULL,
    rack_label VARCHAR(120) NOT NULL,
    CONSTRAINT uq_storage_racks_room_code UNIQUE (room_id, rack_code)
);

CREATE TABLE IF NOT EXISTS storage_shelves (
    shelf_id    BIGSERIAL PRIMARY KEY,
    rack_id     BIGINT       NOT NULL REFERENCES storage_racks(rack_id) ON DELETE RESTRICT,
    shelf_code  VARCHAR(50)  NOT NULL,
    shelf_label VARCHAR(120) NOT NULL,
    CONSTRAINT uq_storage_shelves_rack_code UNIQUE (rack_id, shelf_code)
);

CREATE TABLE IF NOT EXISTS storage_locations (
    location_id       BIGSERIAL PRIMARY KEY,
    tracked_entity_id BIGINT      NOT NULL UNIQUE,
    entity_kind       VARCHAR(30) NOT NULL DEFAULT 'STORAGE_LOCATION' CHECK (entity_kind = 'STORAGE_LOCATION'),
    shelf_id          BIGINT      NOT NULL REFERENCES storage_shelves(shelf_id) ON DELETE RESTRICT,
    position_code     VARCHAR(50) NOT NULL,
    is_active         BOOLEAN     NOT NULL DEFAULT TRUE,
    CONSTRAINT fk_storage_locations_tracked_entity
        FOREIGN KEY (tracked_entity_id, entity_kind)
        REFERENCES tracked_entities(tracked_entity_id, entity_kind)
        ON DELETE RESTRICT,
    CONSTRAINT uq_storage_locations_shelf_pos UNIQUE (shelf_id, position_code)
);

CREATE TABLE IF NOT EXISTS storage_assignments (
    storage_assignment_id BIGSERIAL PRIMARY KEY,
    bundle_id             BIGINT      NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    location_id           BIGINT      NOT NULL REFERENCES storage_locations(location_id) ON DELETE RESTRICT,
    assignment_status     VARCHAR(30) NOT NULL DEFAULT 'STORED'
        CHECK (assignment_status IN ('STORED', 'RETRIEVED', 'RELOCATED')),
    stored_by_staff_id    BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    stored_at             TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    retrieved_by_staff_id BIGINT      NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    retrieved_at          TIMESTAMPTZ NULL,
    notes                 TEXT        NULL
);

-- Phase 16 (027_phase16_record_section_storage_tracking.sql) adds is_active on
-- storage_racks/storage_shelves, position_label & is_exclusive on storage_locations,
-- RETRIEVED_PENDING_DISPATCH + exclusive position uniqueness on storage_assignments,
-- case_bundles.storage_status/latest_storage_assignment_id, and RECORD_TO_BENCH /
-- STORE_TO_BENCH workflow rules (Phase 15 Miscellaneous remains ON HOLD).
-- A bundle can have only one active STORED or RETRIEVED_PENDING_DISPATCH placement at a time
CREATE UNIQUE INDEX IF NOT EXISTS uq_storage_assignments_active_bundle
    ON storage_assignments (bundle_id)
    WHERE assignment_status IN ('STORED', 'RETRIEVED_PENDING_DISPATCH');

CREATE TABLE IF NOT EXISTS inventory_checks (
    check_id            BIGSERIAL PRIMARY KEY,
    room_id             BIGINT      NOT NULL REFERENCES storage_rooms(room_id) ON DELETE RESTRICT,
    location_id         BIGINT      NULL REFERENCES storage_locations(location_id) ON DELETE RESTRICT,
    bundle_id           BIGINT      NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    verification_status VARCHAR(30) NOT NULL
        CHECK (verification_status IN ('VERIFIED_PRESENT', 'MISSING', 'MISPLACED', 'DAMAGED')),
    checked_by_staff_id BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    checked_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    remarks             TEXT        NULL
);

CREATE TABLE IF NOT EXISTS case_properties (
    property_id                  BIGSERIAL PRIMARY KEY,
    tracked_entity_id            BIGINT       NOT NULL UNIQUE,
    entity_kind                  VARCHAR(30)  NOT NULL DEFAULT 'CASE_PROPERTY' CHECK (entity_kind = 'CASE_PROPERTY'),
    case_id                      BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    property_reference_number    VARCHAR(100) NOT NULL UNIQUE,
    property_description         TEXT         NOT NULL,
    quantity                     INTEGER      NOT NULL DEFAULT 1 CHECK (quantity > 0),
    condition_description        VARCHAR(255) NOT NULL,
    seal_number                  VARCHAR(100) NULL,
    seal_status                  VARCHAR(30)  NOT NULL DEFAULT 'INTACT'
        CHECK (seal_status IN ('INTACT', 'UNSEALED', 'RESEALED', 'NOT_APPLICABLE')),
    custodian_staff_id           BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    storage_location_id          BIGINT       NULL REFERENCES storage_locations(location_id) ON DELETE RESTRICT,
    property_status              VARCHAR(30)  NOT NULL DEFAULT 'IN_CUSTODY'
        CHECK (property_status IN ('IN_CUSTODY', 'IN_TRANSIT', 'PRODUCED_IN_COURT', 'RELEASED', 'DISPOSED')),
    disposal_or_release_order_ref VARCHAR(150) NULL,
    disposed_or_released_at      TIMESTAMPTZ  NULL,
    created_by                   BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    created_at                   TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at                   TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_case_properties_tracked_entity
        FOREIGN KEY (tracked_entity_id, entity_kind)
        REFERENCES tracked_entities(tracked_entity_id, entity_kind)
        ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS property_movements (
    property_movement_id     BIGSERIAL PRIMARY KEY,
    property_id              BIGINT  NOT NULL REFERENCES case_properties(property_id) ON DELETE RESTRICT,
    movement_id              BIGINT  NOT NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    seal_verified_on_dispatch BOOLEAN NOT NULL DEFAULT TRUE,
    seal_verified_on_receipt  BOOLEAN NULL
);


-- =========================================================================
-- Source: 007_create_retention_audit_triggers.sql
-- =========================================================================
-- Migration 007: Retention, Destruction Governance, Audit Logs & Immutability Triggers
-- Configurable retention rules (no hardcoded official periods) and database-level history protection.

CREATE TABLE IF NOT EXISTS retention_policies (
    policy_id                            SMALLSERIAL PRIMARY KEY,
    policy_code                          VARCHAR(50)  NOT NULL UNIQUE,
    policy_name                          VARCHAR(150) NOT NULL,
    case_type                            VARCHAR(60)  NULL,
    retention_years                      INTEGER      NULL CHECK (retention_years IS NULL OR retention_years > 0),
    requires_competent_authority_approval BOOLEAN     NOT NULL DEFAULT TRUE,
    is_active                            BOOLEAN      NOT NULL DEFAULT TRUE,
    notes                                TEXT         NULL
);

CREATE TABLE IF NOT EXISTS retention_reviews (
    review_id            BIGSERIAL PRIMARY KEY,
    case_id              BIGINT      NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id            BIGINT      NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    policy_id            SMALLINT    NOT NULL REFERENCES retention_policies(policy_id) ON DELETE RESTRICT,
    review_date          DATE        NOT NULL,
    eligibility_status   VARCHAR(30) NOT NULL
        CHECK (eligibility_status IN ('ELIGIBLE', 'NOT_ELIGIBLE', 'LEGAL_HOLD', 'PRESERVED_PERMANENTLY')),
    legal_hold_flag      BOOLEAN     NOT NULL DEFAULT FALSE,
    legal_hold_reason    TEXT        NULL,
    reviewed_by_staff_id BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    created_at           TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_retention_legal_hold
        CHECK (NOT legal_hold_flag OR eligibility_status = 'LEGAL_HOLD')
);

CREATE TABLE IF NOT EXISTS destruction_approvals (
    approval_id              BIGSERIAL PRIMARY KEY,
    review_id                BIGINT       NOT NULL REFERENCES retention_reviews(review_id) ON DELETE RESTRICT,
    approval_status          VARCHAR(30)  NOT NULL DEFAULT 'PENDING'
        CHECK (approval_status IN ('PENDING', 'APPROVED', 'REJECTED', 'DEFERRED')),
    requested_by_staff_id    BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    requested_at             TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    competent_authority_name VARCHAR(150) NULL,
    authority_order_reference VARCHAR(150) NULL,
    decided_by_staff_id      BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    decided_at               TIMESTAMPTZ  NULL,
    decision_notes           TEXT         NULL,
    CONSTRAINT uq_destruction_approvals_id_status UNIQUE (approval_id, approval_status)
);

CREATE TABLE IF NOT EXISTS destruction_records (
    destruction_record_id BIGSERIAL PRIMARY KEY,
    approval_id           BIGINT       NOT NULL UNIQUE,
    approval_status_guard VARCHAR(30)  NOT NULL DEFAULT 'APPROVED' CHECK (approval_status_guard = 'APPROVED'),
    bundle_id             BIGINT       NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    executed_at           TIMESTAMPTZ  NOT NULL,
    execution_method      VARCHAR(100) NOT NULL,
    executed_by_staff_id  BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    witness_staff_id      BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    certificate_reference VARCHAR(150) NOT NULL UNIQUE,
    remarks               TEXT         NULL,
    CONSTRAINT fk_destruction_records_approved
        FOREIGN KEY (approval_id, approval_status_guard)
        REFERENCES destruction_approvals(approval_id, approval_status)
        ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS audit_logs (
    audit_log_id     BIGSERIAL PRIMARY KEY,
    actor_user_id    BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    module_code      VARCHAR(50) NOT NULL,
    action_type      VARCHAR(60) NOT NULL,
    target_table     VARCHAR(80) NOT NULL,
    target_record_id VARCHAR(80) NOT NULL,
    before_state     JSONB       NULL,
    after_state      JSONB       NULL,
    source_ip        INET        NULL,
    occurred_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- =========================================================================
-- Trigger Functions for Timestamp Maintenance & Immutability Protection
-- =========================================================================

CREATE OR REPLACE FUNCTION fn_set_updated_at()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    NEW.updated_at := NOW();
    RETURN NEW;
END;
$$;

CREATE OR REPLACE FUNCTION fn_prevent_record_delete()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Deletion is prohibited on protected judicial table: %', TG_TABLE_NAME
        USING ERRCODE = '42501';
END;
$$;

CREATE OR REPLACE FUNCTION fn_prevent_immutable_mutation()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Modification or deletion is prohibited on immutable ledger table: %', TG_TABLE_NAME
        USING ERRCODE = '42501';
END;
$$;

-- Apply updated_at triggers
DO $$
DECLARE
    tbl TEXT;
BEGIN
    FOREACH tbl IN ARRAY ARRAY[
        'courts', 'sections', 'section_tables', 'staff', 'users',
        'cases', 'case_bundles', 'documents', 'adr_referrals',
        'perusal_requests', 'records_requisitions', 'administrative_requests',
        'case_properties'
    ]
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_%I_updated_at ON %I;', tbl, tbl);
        EXECUTE format(
            'CREATE TRIGGER trg_%I_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION fn_set_updated_at();',
            tbl, tbl
        );
    END LOOP;
END;
$$;

-- Enforce append-only immutability on audit_logs and custody_history
DROP TRIGGER IF EXISTS trg_audit_logs_immutable ON audit_logs;
CREATE TRIGGER trg_audit_logs_immutable
    BEFORE UPDATE OR DELETE ON audit_logs
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

DROP TRIGGER IF EXISTS trg_custody_history_immutable ON custody_history;
CREATE TRIGGER trg_custody_history_immutable
    BEFORE UPDATE OR DELETE ON custody_history
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

-- Prevent deletion of core judicial records and movement history
DO $$
DECLARE
    protected_tbl TEXT;
BEGIN
    FOREACH protected_tbl IN ARRAY ARRAY[
        'cases', 'case_bundles', 'documents', 'movements', 'movement_receipts', 'court_transfers'
    ]
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_%I_no_delete ON %I;', protected_tbl, protected_tbl);
        EXECUTE format(
            'CREATE TRIGGER trg_%I_no_delete BEFORE DELETE ON %I FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();',
            protected_tbl, protected_tbl
        );
    END LOOP;
END;
$$;


-- =========================================================================
-- Source: 008_create_indexes.sql
-- =========================================================================
-- Migration 008: Performance & Operational Query Indexes
-- Supports movement history, pending receipt queues, QR scans, case lookups, storage, and audit reporting.

-- Organisational & RBAC Indexes
CREATE INDEX IF NOT EXISTS idx_sections_court_type ON sections (court_id, section_type_id);
CREATE INDEX IF NOT EXISTS idx_section_tables_section ON section_tables (section_id);
CREATE INDEX IF NOT EXISTS idx_user_assignments_user_active ON user_assignments (user_id, is_active);
CREATE INDEX IF NOT EXISTS idx_user_assignments_court_section ON user_assignments (court_id, section_id, table_id);
CREATE INDEX IF NOT EXISTS idx_login_history_user_time ON login_history (user_id, occurred_at DESC);

-- Cases, Bundles, Documents & QR Indexes
CREATE INDEX IF NOT EXISTS idx_cases_current_court_status ON cases (current_court_id, case_status_code);
CREATE INDEX IF NOT EXISTS idx_cases_filing_date ON cases (filing_date DESC);
CREATE INDEX IF NOT EXISTS idx_case_bundles_case_id ON case_bundles (case_id);
CREATE INDEX IF NOT EXISTS idx_case_bundles_custody ON case_bundles (responsible_court_id, current_section_id, current_movement_status);
CREATE INDEX IF NOT EXISTS idx_documents_case_id ON documents (case_id);
CREATE INDEX IF NOT EXISTS idx_documents_bundle_id ON documents (bundle_id);
CREATE INDEX IF NOT EXISTS idx_documents_custody ON documents (physical_presence_status, current_section_id, current_movement_status);
CREATE INDEX IF NOT EXISTS idx_document_copies_original ON document_copies (original_document_id);
CREATE INDEX IF NOT EXISTS idx_qr_codes_entity ON qr_codes (tracked_entity_id, qr_status);

-- Dispatch, Pending Receipt & Custody History Indexes
CREATE INDEX IF NOT EXISTS idx_movements_entity_time ON movements (tracked_entity_id, dispatched_at DESC);
CREATE INDEX IF NOT EXISTS idx_movements_pending_receipt_dest
    ON movements (destination_court_id, destination_section_id, destination_table_id, dispatched_at DESC)
    WHERE movement_status_code = 'IN_TRANSIT';
CREATE INDEX IF NOT EXISTS idx_movements_source_time ON movements (source_section_id, dispatched_at DESC);
CREATE INDEX IF NOT EXISTS idx_movement_receipts_received_at ON movement_receipts (receiving_section_id, received_at DESC);
CREATE INDEX IF NOT EXISTS idx_custody_history_entity_time ON custody_history (tracked_entity_id, verified_at DESC);
CREATE INDEX IF NOT EXISTS idx_court_transfers_case_status ON court_transfers (case_id, transfer_status);

-- Special Workflows, Storage, Property & Audit Indexes
CREATE INDEX IF NOT EXISTS idx_adr_referrals_case_status ON adr_referrals (case_id, adr_status);
CREATE INDEX IF NOT EXISTS idx_perusal_requests_case_status ON perusal_requests (case_id, perusal_status);
CREATE INDEX IF NOT EXISTS idx_records_requisitions_courts ON records_requisitions (requesting_court_id, owning_court_id, requisition_status);
CREATE INDEX IF NOT EXISTS idx_admin_requests_authority_status ON administrative_requests (requesting_authority, request_category, request_status);
CREATE INDEX IF NOT EXISTS idx_storage_assignments_location ON storage_assignments (location_id, assignment_status);
CREATE INDEX IF NOT EXISTS idx_case_properties_case_status ON case_properties (case_id, property_status);
CREATE INDEX IF NOT EXISTS idx_retention_reviews_case ON retention_reviews (case_id, eligibility_status);
CREATE INDEX IF NOT EXISTS idx_audit_logs_module_time ON audit_logs (module_code, occurred_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_logs_target ON audit_logs (target_table, target_record_id);


-- =========================================================================
-- Source: 010_reconcile_auth_security_indexes.sql
-- =========================================================================
-- Migration 010: Reconcile Authentication, Rate-Limiting & Unique Assignment Indexes
--
-- Investigation Context:
--   Both judicial_track_dev and judicial_track_test recorded an external entry
--   `009_phase03_auth_security_indexes.sql` (SHA-256: 875f13a4...) in `schema_migrations`
--   prior to Phase 03 reconciliation, without the corresponding SQL file committed in Git.
--   Schema comparison confirmed that entry introduced four indexes (zero table/column/
--   constraint/trigger drift).
--
-- Reconciliation Policy:
--   Numbered 010 (intentionally skipping 009) so existing `schema_migrations` history and
--   checksums in judicial_track_dev / judicial_track_test are preserved untouched, while any
--   fresh database built strictly from repository migrations reproduces the exact same indexes.

-- 1. Accelerate sliding-window rate-limiting lookups by attempted username
CREATE INDEX IF NOT EXISTS idx_login_history_username_time
    ON login_history (attempted_username, occurred_at DESC);

-- 2. Accelerate sliding-window rate-limiting lookups by client IP address
CREATE INDEX IF NOT EXISTS idx_login_history_ip_time
    ON login_history (source_ip, occurred_at DESC)
    WHERE source_ip IS NOT NULL;

-- 3. Accelerate actor-scoped administrative audit log queries
CREATE INDEX IF NOT EXISTS idx_audit_logs_actor_time
    ON audit_logs (actor_user_id, occurred_at DESC)
    WHERE actor_user_id IS NOT NULL;

-- 4. Enforce uniqueness of active user role/organisational scope assignments at the DB layer
CREATE UNIQUE INDEX IF NOT EXISTS uq_user_assignments_active_unique
    ON user_assignments (
        user_id,
        role_id,
        assignment_scope,
        COALESCE(court_id::INTEGER, 0),
        COALESCE(section_id, 0::BIGINT),
        COALESCE(table_id, 0::BIGINT)
    )
    WHERE is_active = TRUE;


-- =========================================================================
-- Source: 011_enforce_single_active_assignment.sql
-- =========================================================================
-- Migration 011: Enforce Strict Single Active Role and Single Active Assignment Per User
--
-- Business Rule:
--   ONE USER = ONE ROLE = ONE ACTIVE ORGANISATIONAL ASSIGNMENT.
--   Historical inactive or revoked assignments (is_active = FALSE) are preserved for audit history.
--
-- Pre-condition:
--   Any legacy user holding multiple active assignments must be explicitly reconciled by a
--   Super Administrator before this index is created (via `php scripts/reconcile_assignments.php`
--   or `/admin/roles/reconcile.php`). Never auto-select or delete assignment history.

DO $$
DECLARE
    conflict_count INTEGER;
BEGIN
    SELECT COUNT(*) INTO conflict_count
    FROM (
        SELECT user_id
        FROM user_assignments
        WHERE is_active = TRUE
        GROUP BY user_id
        HAVING COUNT(*) > 1
    ) AS conflicts;

    IF conflict_count > 0 THEN
        RAISE EXCEPTION 'Cannot enforce single active assignment: % user(s) currently hold multiple active assignments. Reconcile conflicts explicitly first.', conflict_count
            USING ERRCODE = '23505';
    END IF;
END;
$$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_user_assignments_one_active_per_user
    ON user_assignments (user_id)
    WHERE is_active = TRUE;

-- =========================================================================
-- Source: 012_phase05_case_registration_fields.sql
-- =========================================================================
-- Migration 012: Phase 05 Common Filing Case Registration, Intended Sealing Allocation & Submission Protection
-- Non-destructive extension of cases, case_bundles, and COMMON_FILING_STAFF audit view permission.

ALTER TABLE cases
    ADD COLUMN IF NOT EXISTS intended_sealing_section_id BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS registered_section_id       BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS registered_table_id         BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS party_summary               VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS registration_remarks        TEXT NULL,
    ADD COLUMN IF NOT EXISTS submission_token            VARCHAR(64) NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'uq_cases_submission_token'
          AND conrelid = 'cases'::regclass
    ) THEN
        ALTER TABLE cases
            ADD CONSTRAINT uq_cases_submission_token UNIQUE (submission_token);
    END IF;
END;
$$;

ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS bundle_description TEXT NULL;

CREATE INDEX IF NOT EXISTS idx_cases_sealing_section
    ON cases (intended_sealing_section_id)
    WHERE intended_sealing_section_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_cases_registered_scope
    ON cases (registered_section_id, registered_table_id, created_at DESC)
    WHERE registered_section_id IS NOT NULL;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'AUDIT_VIEW_REPORTS'
WHERE r.role_code = 'COMMON_FILING_STAFF'
ON CONFLICT (role_id, permission_id) DO NOTHING;

-- =========================================================================
-- Source: 013_enforce_single_bundle_per_case.sql
-- =========================================================================
-- Migration 013: Enforce Strictly One Physical Case Bundle Per Case
-- ONE CASE = ONE PHYSICAL BUNDLE = ONE UNIQUE BUNDLE QR CODE.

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

-- =========================================================================
-- Source: 014_phase06_qr_label_management.sql
-- =========================================================================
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


-- =========================================================================
-- Source: 015_phase07_movement_bundle_documents.sql
-- =========================================================================
CREATE TABLE IF NOT EXISTS movement_bundle_documents (
    movement_bundle_doc_id BIGSERIAL PRIMARY KEY,
    movement_id            BIGINT      NOT NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    document_id            BIGINT      NOT NULL REFERENCES documents(document_id) ON DELETE RESTRICT,
    tracked_entity_id      BIGINT      NOT NULL REFERENCES tracked_entities(tracked_entity_id) ON DELETE RESTRICT,
    presence_at_dispatch   VARCHAR(30) NOT NULL
        CHECK (presence_at_dispatch IN ('IN_BUNDLE', 'RETURNED_TO_BUNDLE')),
    created_at             TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_movement_bundle_documents_pair UNIQUE (movement_id, document_id)
);

CREATE INDEX IF NOT EXISTS idx_movement_bundle_docs_movement
    ON movement_bundle_documents (movement_id);

CREATE INDEX IF NOT EXISTS idx_movement_bundle_docs_doc
    ON movement_bundle_documents (document_id, movement_id DESC);

DROP TRIGGER IF EXISTS trg_movement_bundle_documents_immutable ON movement_bundle_documents;
CREATE TRIGGER trg_movement_bundle_documents_immutable
    BEFORE UPDATE OR DELETE ON movement_bundle_documents
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();


-- =========================================================================
-- Source: 016_make_other_destination_text_optional.sql
-- =========================================================================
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


-- =========================================================================
-- Source: 017_phase08_sealing_records.sql
-- =========================================================================
INSERT INTO permissions (permission_code, module_code, description)
VALUES (
    'BUNDLE_SEAL',
    'DISPATCH_RECEIPT',
    'Confirm physical sealing completion for received case bundles inside court Sealing Section.'
)
ON CONFLICT (permission_code) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'BUNDLE_SEAL'
WHERE r.role_code IN ('SUPER_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;

CREATE TABLE IF NOT EXISTS bundle_sealing_records (
    sealing_record_id    BIGSERIAL PRIMARY KEY,
    bundle_id            BIGINT       NOT NULL,
    case_id              BIGINT       NOT NULL,
    receipt_id           BIGINT       NOT NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    sealing_stage        VARCHAR(40)  NOT NULL DEFAULT 'INITIAL_SEALING',
    court_id             SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    sealing_section_id   BIGINT       NOT NULL,
    sealing_table_id     BIGINT       NULL,
    scope_key            VARCHAR(20)  GENERATED ALWAYS AS (court_id::TEXT) STORED,
    sealed_by_staff_id   BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    sealed_by_user_id    BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    sealed_at            TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    sealing_remarks      TEXT         NULL,
    created_at           TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_sealing_records_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_sealing_records_section
        FOREIGN KEY (sealing_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_sealing_records_table
        FOREIGN KEY (sealing_table_id, sealing_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_sealing_records_bundle_time
    ON bundle_sealing_records (bundle_id, sealed_at DESC);

CREATE INDEX IF NOT EXISTS idx_sealing_records_section_time
    ON bundle_sealing_records (sealing_section_id, sealed_at DESC);

CREATE INDEX IF NOT EXISTS idx_sealing_records_court_time
    ON bundle_sealing_records (court_id, sealed_at DESC);

DROP TRIGGER IF EXISTS trg_bundle_sealing_records_immutable ON bundle_sealing_records;
CREATE TRIGGER trg_bundle_sealing_records_immutable
    BEFORE UPDATE OR DELETE ON bundle_sealing_records
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS sealing_status VARCHAR(30) NOT NULL DEFAULT 'NOT_APPLICABLE'
        CHECK (sealing_status IN ('NOT_APPLICABLE', 'PENDING_SEALING', 'SEALED')),
    ADD COLUMN IF NOT EXISTS latest_sealing_record_id BIGINT NULL REFERENCES bundle_sealing_records(sealing_record_id) ON DELETE RESTRICT;

CREATE INDEX IF NOT EXISTS idx_case_bundles_section_sealing_status
    ON case_bundles (current_section_id, sealing_status)
    WHERE current_section_id IS NOT NULL;


-- =========================================================================
-- Source: 018_phase09_scrutiny_records.sql
-- =========================================================================
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'CASE_VERIFY_PERMANENT'
WHERE r.role_code IN ('SECTION_STAFF', 'TABLE_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'uq_documents_id_bundle_case'
          AND conrelid = 'documents'::regclass
    ) THEN
        ALTER TABLE documents
            ADD CONSTRAINT uq_documents_id_bundle_case UNIQUE (document_id, bundle_id, case_id);
    END IF;
END;
$$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_cases_original_court_perm_number_ci
    ON cases (original_court_id, LOWER(btrim(permanent_case_number)))
    WHERE permanent_case_number IS NOT NULL;

CREATE TABLE IF NOT EXISTS scrutiny_records (
    scrutiny_record_id        BIGSERIAL PRIMARY KEY,
    bundle_id                 BIGINT       NOT NULL,
    case_id                   BIGINT       NOT NULL,
    receipt_id                BIGINT       NOT NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    index_version_id          BIGINT       NOT NULL REFERENCES document_index_versions(index_version_id) ON DELETE RESTRICT,
    scrutiny_stage            VARCHAR(40)  NOT NULL DEFAULT 'INITIAL_SCRUTINY'
        CHECK (scrutiny_stage IN ('INITIAL_SCRUTINY')),
    verification_result       VARCHAR(30)  NOT NULL
        CHECK (verification_result IN ('VERIFIED', 'DISCREPANCY_RECORDED')),
    assigned_permanent_number VARCHAR(80)  NULL,
    court_id                  SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    scrutiny_section_id       BIGINT       NOT NULL,
    scrutiny_table_id         BIGINT       NULL,
    scope_key                 VARCHAR(20)  GENERATED ALWAYS AS (court_id::TEXT) STORED,
    verified_by_staff_id      BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    verified_by_user_id       BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    verified_at               TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    scrutiny_remarks          TEXT         NULL,
    created_at                TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_scrutiny_records_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_scrutiny_records_section
        FOREIGN KEY (scrutiny_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_scrutiny_records_table
        FOREIGN KEY (scrutiny_table_id, scrutiny_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT chk_scrutiny_verified_perm_number
        CHECK (
            (verification_result = 'VERIFIED' AND assigned_permanent_number IS NOT NULL AND length(btrim(assigned_permanent_number)) > 0)
            OR (verification_result = 'DISCREPANCY_RECORDED' AND assigned_permanent_number IS NULL)
        )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_scrutiny_one_verified_initial_per_case
    ON scrutiny_records (case_id, scrutiny_stage)
    WHERE verification_result = 'VERIFIED';

CREATE INDEX IF NOT EXISTS idx_scrutiny_records_case_time
    ON scrutiny_records (case_id, verified_at DESC);

CREATE INDEX IF NOT EXISTS idx_scrutiny_records_section_time
    ON scrutiny_records (scrutiny_section_id, verified_at DESC);

DROP TRIGGER IF EXISTS trg_scrutiny_records_immutable ON scrutiny_records;
CREATE TRIGGER trg_scrutiny_records_immutable
    BEFORE UPDATE OR DELETE ON scrutiny_records
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

CREATE TABLE IF NOT EXISTS scrutiny_document_verifications (
    doc_verification_id    BIGSERIAL PRIMARY KEY,
    scrutiny_record_id     BIGINT      NOT NULL REFERENCES scrutiny_records(scrutiny_record_id) ON DELETE RESTRICT,
    document_id            BIGINT      NOT NULL,
    bundle_id              BIGINT      NOT NULL,
    case_id                BIGINT      NOT NULL,
    index_entry_id         BIGINT      NOT NULL REFERENCES document_index_entries(index_entry_id) ON DELETE RESTRICT,
    is_physically_verified BOOLEAN     NOT NULL DEFAULT FALSE,
    verification_status    VARCHAR(30) NOT NULL
        CHECK (verification_status IN (
            'VERIFIED_PRESENT',
            'MISSING_DOCUMENT',
            'INCORRECT_DOCUMENT',
            'PAGE_COUNT_MISMATCH',
            'UNVERIFIED_DOCUMENT',
            'OTHER_DISCREPANCY'
        )),
    remarks                TEXT        NULL,
    created_at             TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_scrutiny_doc_ver_doc
        FOREIGN KEY (document_id, bundle_id, case_id)
        REFERENCES documents(document_id, bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT uq_scrutiny_doc_ver_pair UNIQUE (scrutiny_record_id, document_id)
);

CREATE INDEX IF NOT EXISTS idx_scrutiny_doc_ver_record
    ON scrutiny_document_verifications (scrutiny_record_id);

DROP TRIGGER IF EXISTS trg_scrutiny_doc_ver_immutable ON scrutiny_document_verifications;
CREATE TRIGGER trg_scrutiny_doc_ver_immutable
    BEFORE UPDATE OR DELETE ON scrutiny_document_verifications
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

CREATE TABLE IF NOT EXISTS scrutiny_discrepancies (
    discrepancy_id       BIGSERIAL PRIMARY KEY,
    scrutiny_record_id   BIGINT      NOT NULL REFERENCES scrutiny_records(scrutiny_record_id) ON DELETE RESTRICT,
    case_id              BIGINT      NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id            BIGINT      NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    document_id          BIGINT      NULL REFERENCES documents(document_id) ON DELETE RESTRICT,
    discrepancy_category VARCHAR(40) NOT NULL
        CHECK (discrepancy_category IN (
            'MISSING_DOCUMENT',
            'INCORRECT_DOCUMENT',
            'PAGE_COUNT_MISMATCH',
            'UNVERIFIED_DOCUMENT',
            'OTHER_DISCREPANCY'
        )),
    discrepancy_remarks  TEXT        NOT NULL CHECK (length(btrim(discrepancy_remarks)) > 0),
    resolution_status    VARCHAR(30) NOT NULL DEFAULT 'OPEN'
        CHECK (resolution_status IN ('OPEN', 'RESOLVED')),
    recorded_by_staff_id BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    recorded_by_user_id  BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    recorded_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    resolved_by_staff_id BIGINT      NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    resolved_by_user_id  BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    resolved_at          TIMESTAMPTZ NULL,
    resolution_notes     TEXT        NULL,
    CONSTRAINT chk_scrutiny_disc_resolution
        CHECK (
            (resolution_status = 'OPEN' AND resolved_by_staff_id IS NULL AND resolved_at IS NULL)
            OR (resolution_status = 'RESOLVED' AND resolved_by_staff_id IS NOT NULL AND resolved_at IS NOT NULL)
        )
);

CREATE INDEX IF NOT EXISTS idx_scrutiny_discrepancies_case_status
    ON scrutiny_discrepancies (case_id, resolution_status, recorded_at DESC);

DROP TRIGGER IF EXISTS trg_scrutiny_discrepancies_no_delete ON scrutiny_discrepancies;
CREATE TRIGGER trg_scrutiny_discrepancies_no_delete
    BEFORE DELETE ON scrutiny_discrepancies
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS scrutiny_status VARCHAR(30) NOT NULL DEFAULT 'NOT_APPLICABLE'
        CHECK (scrutiny_status IN ('NOT_APPLICABLE', 'PENDING_SCRUTINY', 'DISCREPANCY_RECORDED', 'VERIFIED')),
    ADD COLUMN IF NOT EXISTS latest_scrutiny_record_id BIGINT NULL REFERENCES scrutiny_records(scrutiny_record_id) ON DELETE RESTRICT;

CREATE INDEX IF NOT EXISTS idx_case_bundles_section_scrutiny_status
    ON case_bundles (current_section_id, scrutiny_status)
    WHERE current_section_id IS NOT NULL;

-- =========================================================================
-- Phase 10: Bench Clerk Responsibility & Temporary Issue / Return Lifecycle
-- =========================================================================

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

-- =========================================================================
-- Phase 11: Court Hall Hearing Outcomes, Adjournments & Final Disposal
-- =========================================================================

CREATE TABLE IF NOT EXISTS hearing_outcomes (
    outcome_code                   VARCHAR(40)  PRIMARY KEY,
    outcome_name                   VARCHAR(120) NOT NULL UNIQUE,
    requires_next_hearing_date     BOOLEAN      NOT NULL DEFAULT FALSE,
    allows_next_hearing_date       BOOLEAN      NOT NULL DEFAULT FALSE,
    is_administrative_only         BOOLEAN      NOT NULL DEFAULT FALSE,
    triggers_disposal_confirmation BOOLEAN      NOT NULL DEFAULT FALSE,
    display_order                  SMALLINT     NOT NULL,
    is_active                      BOOLEAN      NOT NULL DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS case_hearings (
    hearing_id                     BIGSERIAL    PRIMARY KEY,
    case_id                        BIGINT       NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id                      BIGINT       NOT NULL,
    temporary_issue_id             BIGINT       NULL REFERENCES temporary_issues(temporary_issue_id) ON DELETE RESTRICT,
    movement_receipt_id            BIGINT       NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    hearing_sequence               INTEGER      NOT NULL CHECK (hearing_sequence > 0),
    court_id                       SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    court_hall_section_id          BIGINT       NOT NULL,
    court_hall_table_id            BIGINT       NULL,
    scope_key                      VARCHAR(20)  GENERATED ALWAYS AS (court_id::TEXT) STORED,
    responsible_bench_section_id   BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    responsible_bench_table_id     BIGINT       NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    actual_hearing_date            DATE         NOT NULL,
    outcome_code                   VARCHAR(40)  NOT NULL REFERENCES hearing_outcomes(outcome_code) ON DELETE RESTRICT,
    next_hearing_date              DATE         NULL,
    next_date_pending              BOOLEAN      NOT NULL DEFAULT FALSE,
    order_reference                VARCHAR(150) NULL,
    is_disposal_confirmed          BOOLEAN      NOT NULL DEFAULT FALSE,
    confirmed_disposal_date        DATE         NULL,
    disposal_confirmed_by_staff_id BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    disposal_confirmed_by_user_id  BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    disposal_confirmed_at          TIMESTAMPTZ  NULL,
    remarks                        TEXT         NULL,
    submission_token               VARCHAR(64)  NOT NULL UNIQUE,
    supersedes_hearing_id          BIGINT       NULL REFERENCES case_hearings(hearing_id) ON DELETE RESTRICT,
    recorded_by_staff_id           BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    recorded_by_user_id            BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    recorded_at                    TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_case_hearings_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_case_hearings_section
        FOREIGN KEY (court_hall_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_case_hearings_table
        FOREIGN KEY (court_hall_table_id, court_hall_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT uq_case_hearings_case_seq UNIQUE (case_id, hearing_sequence),
    CONSTRAINT chk_case_hearings_next_date
        CHECK (next_hearing_date IS NULL OR next_hearing_date >= actual_hearing_date),
    CONSTRAINT chk_case_hearings_adjournment
        CHECK (
            outcome_code <> 'ADJOURNED'
            OR next_hearing_date IS NOT NULL
            OR next_date_pending = TRUE
        ),
    CONSTRAINT chk_case_hearings_disposal
        CHECK (
            (is_disposal_confirmed = FALSE AND confirmed_disposal_date IS NULL AND disposal_confirmed_at IS NULL)
            OR (
                is_disposal_confirmed = TRUE
                AND outcome_code = 'FINAL_DISPOSAL'
                AND confirmed_disposal_date IS NOT NULL
                AND order_reference IS NOT NULL
                AND length(btrim(order_reference)) > 0
                AND disposal_confirmed_by_staff_id IS NOT NULL
                AND disposal_confirmed_by_user_id IS NOT NULL
                AND disposal_confirmed_at IS NOT NULL
            )
        )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_case_hearings_one_confirmed_disposal
    ON case_hearings (case_id)
    WHERE is_disposal_confirmed = TRUE;

CREATE INDEX IF NOT EXISTS idx_case_hearings_case_date
    ON case_hearings (case_id, actual_hearing_date DESC, hearing_sequence DESC);

CREATE INDEX IF NOT EXISTS idx_case_hearings_hall_dates
    ON case_hearings (court_hall_section_id, court_hall_table_id, actual_hearing_date, next_hearing_date);

CREATE INDEX IF NOT EXISTS idx_case_hearings_temp_issue
    ON case_hearings (temporary_issue_id)
    WHERE temporary_issue_id IS NOT NULL;

DROP TRIGGER IF EXISTS trg_case_hearings_immutable ON case_hearings;
CREATE TRIGGER trg_case_hearings_immutable
    BEFORE UPDATE OR DELETE ON case_hearings
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

ALTER TABLE cases
    ADD COLUMN IF NOT EXISTS latest_hearing_id           BIGINT      NULL REFERENCES case_hearings(hearing_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS latest_hearing_date         DATE        NULL,
    ADD COLUMN IF NOT EXISTS latest_hearing_outcome_code VARCHAR(40) NULL REFERENCES hearing_outcomes(outcome_code) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS next_hearing_date           DATE        NULL,
    ADD COLUMN IF NOT EXISTS next_hearing_date_pending   BOOLEAN     NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS is_pending_storage          BOOLEAN     NOT NULL DEFAULT FALSE;

CREATE INDEX IF NOT EXISTS idx_cases_next_hearing
    ON cases (current_court_id, responsible_bench_section_id, next_hearing_date)
    WHERE next_hearing_date IS NOT NULL;



-- =========================================================================
-- Source: 028_staff_qr_pin_authentication.sql
-- =========================================================================
CREATE TABLE IF NOT EXISTS staff_qr_credentials (
    staff_qr_credential_id BIGSERIAL    PRIMARY KEY,
    user_id                BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    credential_digest      CHAR(64)     NOT NULL,
    credential_version     INTEGER      NOT NULL DEFAULT 1,
    credential_status      VARCHAR(24)  NOT NULL DEFAULT 'PENDING_PIN_SETUP'
        CHECK (credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED', 'REVOKED')),
    pin_hash               TEXT         NULL,
    issued_by_user_id      BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    issued_at              TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    pin_created_at         TIMESTAMPTZ  NULL,
    pin_changed_at         TIMESTAMPTZ  NULL,
    last_used_at           TIMESTAMPTZ  NULL,
    failed_pin_attempts    INTEGER      NOT NULL DEFAULT 0 CHECK (failed_pin_attempts >= 0),
    locked_until           TIMESTAMPTZ  NULL,
    revoked_at             TIMESTAMPTZ  NULL,
    revoked_by_user_id     BIGINT       NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    revocation_reason      VARCHAR(255) NULL,
    created_at             TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at             TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_staff_qr_credentials_digest UNIQUE (credential_digest),
    CONSTRAINT chk_staff_qr_digest_hex CHECK (credential_digest ~ '^[0-9a-f]{64}$'),
    CONSTRAINT chk_staff_qr_version_pos CHECK (credential_version >= 1),
    CONSTRAINT chk_staff_qr_active_has_pin CHECK (
        credential_status <> 'ACTIVE' OR pin_hash IS NOT NULL
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_staff_qr_one_non_revoked_per_user
    ON staff_qr_credentials (user_id)
    WHERE credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED');

CREATE INDEX IF NOT EXISTS idx_staff_qr_credentials_user_status
    ON staff_qr_credentials (user_id, credential_status);

CREATE INDEX IF NOT EXISTS idx_staff_qr_credentials_locked_until
    ON staff_qr_credentials (locked_until)
    WHERE locked_until IS NOT NULL;

DROP TRIGGER IF EXISTS trg_staff_qr_credentials_no_delete ON staff_qr_credentials;
CREATE TRIGGER trg_staff_qr_credentials_no_delete
    BEFORE DELETE ON staff_qr_credentials
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

CREATE TABLE IF NOT EXISTS staff_qr_auth_challenges (
    challenge_id           BIGSERIAL   PRIMARY KEY,
    challenge_token_digest CHAR(64)    NOT NULL,
    credential_id          BIGINT      NOT NULL REFERENCES staff_qr_credentials(staff_qr_credential_id) ON DELETE RESTRICT,
    user_id                BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    credential_version     INTEGER     NOT NULL,
    session_hash           CHAR(64)    NOT NULL,
    status                 VARCHAR(16) NOT NULL DEFAULT 'PENDING'
        CHECK (status IN ('PENDING', 'CONSUMED', 'EXPIRED', 'REVOKED')),
    source_ip              INET        NULL,
    expires_at             TIMESTAMPTZ NOT NULL,
    created_at             TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    consumed_at            TIMESTAMPTZ NULL,
    CONSTRAINT uq_staff_qr_challenge_digest UNIQUE (challenge_token_digest),
    CONSTRAINT chk_staff_qr_challenge_hex CHECK (challenge_token_digest ~ '^[0-9a-f]{64}$'),
    CONSTRAINT chk_staff_qr_session_hash_hex CHECK (session_hash ~ '^[0-9a-f]{64}$')
);

CREATE INDEX IF NOT EXISTS idx_staff_qr_challenges_lookup
    ON staff_qr_auth_challenges (session_hash, status, expires_at);

CREATE INDEX IF NOT EXISTS idx_staff_qr_challenges_cred
    ON staff_qr_auth_challenges (credential_id, status);

ALTER TABLE login_history
    ADD COLUMN IF NOT EXISTS auth_method VARCHAR(20) NOT NULL DEFAULT 'PASSWORD';

ALTER TABLE login_history
    DROP CONSTRAINT IF EXISTS chk_login_history_auth_method;

ALTER TABLE login_history
    ADD CONSTRAINT chk_login_history_auth_method
    CHECK (auth_method IN ('PASSWORD', 'STAFF_QR_PIN'));

CREATE INDEX IF NOT EXISTS idx_login_history_method_occurred
    ON login_history (auth_method, occurred_at DESC);

CREATE OR REPLACE FUNCTION fn_touch_staff_qr_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at := NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_staff_qr_credentials_updated_at ON staff_qr_credentials;
CREATE TRIGGER trg_staff_qr_credentials_updated_at
    BEFORE UPDATE ON staff_qr_credentials
    FOR EACH ROW EXECUTE FUNCTION fn_touch_staff_qr_updated_at();
