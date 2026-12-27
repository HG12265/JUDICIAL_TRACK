-- ============================================================================
-- Migration: 030_backfill_role_permissions.sql
-- Purpose:   Ensure role_permissions added in migrations 012, 017, and 018 are
--            present even on freshly provisioned databases where migrations run
--            before database/seeds/001_seed_reference_data.sql.
-- Policy:    - Never modifies previously applied migrations.
--            - Idempotent (ON CONFLICT DO NOTHING).
--            - Does NOT re-enable legacy hearing permissions revoked by 021.
-- ============================================================================

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'AUDIT_VIEW_REPORTS'
WHERE r.role_code = 'COMMON_FILING_STAFF'
ON CONFLICT (role_id, permission_id) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'BUNDLE_SEAL'
WHERE r.role_code IN ('SUPER_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'CASE_VERIFY_PERMANENT'
WHERE r.role_code IN ('SECTION_STAFF', 'TABLE_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;
