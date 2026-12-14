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
