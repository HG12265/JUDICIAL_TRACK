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
