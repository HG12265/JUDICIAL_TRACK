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

-- A bundle can have only one active STORED placement at a time
CREATE UNIQUE INDEX IF NOT EXISTS uq_storage_assignments_active_bundle
    ON storage_assignments (bundle_id)
    WHERE assignment_status = 'STORED';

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
