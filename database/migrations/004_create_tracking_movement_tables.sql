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
    to_court_id                  SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    sending_scrutiny_section_id  BIGINT       NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    receiving_scrutiny_section_id BIGINT      NOT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    movement_id                  BIGINT       NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    transfer_order_reference     VARCHAR(150) NOT NULL,
    authorising_authority        VARCHAR(150) NOT NULL,
    transfer_status              VARCHAR(30)  NOT NULL DEFAULT 'INITIATED'
        CHECK (transfer_status IN ('INITIATED', 'IN_TRANSIT', 'ACKNOWLEDGED', 'REJECTED', 'CANCELLED')),
    initiated_by_staff_id        BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    initiated_at                 TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    acknowledged_by_staff_id     BIGINT       NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    acknowledged_at              TIMESTAMPTZ  NULL,
    remarks                      TEXT         NULL,
    CONSTRAINT chk_court_transfers_distinct_courts CHECK (from_court_id <> to_court_id)
);
