-- Reference Seed 001: Essential Reference Definitions Only
-- Idempotent seed script: safe to re-run without duplicating reference data or inventing court/staff/case records.

-- 1. Roles (Hierarchical RBAC + Common Filing Special Scope)
INSERT INTO roles (role_code, role_name, hierarchy_level, scope_type, description)
VALUES
    ('SUPER_ADMIN',         'Super Administrator',      1, 'DISTRICT',      'District-wide administration across all 33 courts and Common Filing Section.'),
    ('COURT_ADMIN',         'Court Administrator',      2, 'COURT',         'Administrative oversight restricted to an assigned court.'),
    ('SECTION_STAFF',       'Section Staff',            3, 'SECTION',       'Operational access restricted to an assigned court section.'),
    ('TABLE_STAFF',         'Physical Work Table Staff',4, 'TABLE',         'Operational access restricted to an assigned physical work table.'),
    ('COMMON_FILING_STAFF', 'Common Filing Staff',      3, 'COMMON_FILING', 'District-level filing registration and initial dispatch from Common Filing Section.')
ON CONFLICT (role_code) DO NOTHING;

-- 2. Permissions across all 9 Core Functional Modules
INSERT INTO permissions (permission_code, module_code, description)
VALUES
    -- Module 1: Organisation & Staff Administration
    ('ORG_MANAGE_COURTS',           'ADMINISTRATION', 'Manage court, section, and physical work table configuration.'),
    ('USER_MANAGE_ACCOUNTS',        'ADMINISTRATION', 'Manage staff profiles, user accounts, and scoped assignments.'),
    -- Module 2: Case Registration & Verification
    ('CASE_REGISTER_TEMPORARY',     'CASE_REGISTRATION', 'Register new cases at Common Filing Section and assign temporary numbers.'),
    ('CASE_VERIFY_PERMANENT',       'CASE_REGISTRATION', 'Verify filings at Scrutiny and assign permanent court case numbers.'),
    -- Module 3: Case Bundle & Individual Document Management
    ('BUNDLE_MANAGE',               'BUNDLE_DOCUMENT', 'Create and maintain physical case bundles and index versions.'),
    ('DOCUMENT_MANAGE',             'BUNDLE_DOCUMENT', 'Register, order, and manage individual physical documents inside bundles.'),
    -- Module 4: QR Identity Registry
    ('QR_ISSUE_AND_PRINT',          'QR_IDENTITY', 'Issue opaque QR identities and record label print/reprint history.'),
    -- Module 5: Scan-Based Dispatch & Receipt Acknowledgement
    ('MOVEMENT_DISPATCH',           'DISPATCH_RECEIPT', 'Scan QR codes and dispatch bundles or documents to internal or Other destinations.'),
    ('MOVEMENT_RECEIVE',            'DISPATCH_RECEIPT', 'Scan QR codes and formally acknowledge receipt of incoming items.'),
    -- Module 6: Inter-Court Transfer
    ('TRANSFER_INITIATE',           'INTER_COURT_TRANSFER', 'Initiate authorised permanent inter-court transfers from Scrutiny.'),
    ('TRANSFER_ACKNOWLEDGE',        'INTER_COURT_TRANSFER', 'Acknowledge incoming permanent inter-court transfers at receiving Scrutiny.'),
    -- Module 7: Copy, Steno & Miscellaneous Workflows
    ('COPY_WORKFLOW_MANAGE',        'SPECIAL_WORKFLOWS', 'Process Copy Section individual document requests and physical copies.'),
    ('ADR_WORKFLOW_MANAGE',         'SPECIAL_WORKFLOWS', 'Manage Mediation and Lok Adalat referrals and return tracking.'),
    ('PERUSAL_MANAGE',              'SPECIAL_WORKFLOWS', 'Record counsel and third-party perusal inspection requests.'),
    ('REQUISITION_MANAGE',          'SPECIAL_WORKFLOWS', 'Process temporary Send for Records requisitions and returns.'),
    ('ADMIN_REQUEST_DISCIPLINARY',  'SPECIAL_WORKFLOWS', 'Access restricted PDJ/CJM disciplinary proceeding requests.'),
    -- Module 8: Record Storage & Case Property Management
    ('STORAGE_MANAGE',              'STORAGE_PROPERTY', 'Manage rooms, racks, shelves, storage positions, and inventory checks.'),
    ('PROPERTY_MANAGE',             'STORAGE_PROPERTY', 'Manage physical case property custody, seals, movements, and release/disposal.'),
    -- Module 9: Retention, Destruction Review & Audit Reports
    ('RETENTION_REVIEW',            'RETENTION_AUDIT', 'Perform record retention reviews and record legal holds.'),
    ('DESTRUCTION_APPROVE',         'RETENTION_AUDIT', 'Record competent authority approvals and destruction execution certificates.'),
    ('AUDIT_VIEW_REPORTS',          'RETENTION_AUDIT', 'View movement history, custody trails, and audit logs within authorised scope.')
ON CONFLICT (permission_code) DO NOTHING;

-- 3. Baseline Role-Permission Mappings
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
CROSS JOIN permissions p
WHERE r.role_code = 'SUPER_ADMIN'
  AND p.permission_code NOT IN ('HEARING_RECORD', 'CASE_FINAL_DISPOSAL_CONFIRM')
ON CONFLICT (role_id, permission_id) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code IN (
    'ORG_MANAGE_COURTS', 'USER_MANAGE_ACCOUNTS', 'CASE_VERIFY_PERMANENT',
    'BUNDLE_MANAGE', 'DOCUMENT_MANAGE', 'QR_ISSUE_AND_PRINT',
    'MOVEMENT_DISPATCH', 'MOVEMENT_RECEIVE', 'TRANSFER_INITIATE',
    'TRANSFER_ACKNOWLEDGE', 'COPY_WORKFLOW_MANAGE', 'ADR_WORKFLOW_MANAGE',
    'PERUSAL_MANAGE', 'REQUISITION_MANAGE', 'STORAGE_MANAGE',
    'PROPERTY_MANAGE', 'RETENTION_REVIEW', 'AUDIT_VIEW_REPORTS'
)
WHERE r.role_code = 'COURT_ADMIN'
ON CONFLICT (role_id, permission_id) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code IN (
    'BUNDLE_MANAGE', 'DOCUMENT_MANAGE', 'QR_ISSUE_AND_PRINT',
    'MOVEMENT_DISPATCH', 'MOVEMENT_RECEIVE', 'COPY_WORKFLOW_MANAGE',
    'ADR_WORKFLOW_MANAGE', 'PERUSAL_MANAGE', 'REQUISITION_MANAGE',
    'STORAGE_MANAGE', 'PROPERTY_MANAGE', 'AUDIT_VIEW_REPORTS'
)
WHERE r.role_code = 'SECTION_STAFF'
ON CONFLICT (role_id, permission_id) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code IN (
    'BUNDLE_MANAGE', 'DOCUMENT_MANAGE', 'MOVEMENT_DISPATCH', 'MOVEMENT_RECEIVE'
)
WHERE r.role_code = 'TABLE_STAFF'
ON CONFLICT (role_id, permission_id) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code IN (
    'CASE_REGISTER_TEMPORARY', 'BUNDLE_MANAGE', 'DOCUMENT_MANAGE',
    'QR_ISSUE_AND_PRINT', 'MOVEMENT_DISPATCH', 'MOVEMENT_RECEIVE',
    'AUDIT_VIEW_REPORTS'
)
WHERE r.role_code = 'COMMON_FILING_STAFF'
ON CONFLICT (role_id, permission_id) DO NOTHING;

-- 4. Section Types (Distinguishing district-level Common Filing, Record Section, and Store Room)
INSERT INTO section_types (type_code, type_name, scope_level, is_central_hub, description)
VALUES
    ('COMMON_FILING',  'Common Filing Section',          'DISTRICT', FALSE, 'Single district-level filing intake section serving all 33 courts.'),
    ('SEALING',        'Sealing Section',                'COURT',    FALSE, 'Court-level sealing section receiving initial dispatches from Common Filing.'),
    ('SCRUTINY',       'Scrutiny (Sheristadar) Section', 'COURT',    FALSE, 'Verification, permanent case number assignment, inter-court transfers, and PDJ/CJM transmission.'),
    ('BENCH_CLERK',    'Bench Clerk Section',            'COURT',    TRUE,  'Central working custody hub for court proceedings and inter-section routing.'),
    ('COPY',           'Copy Section',                   'COURT',    FALSE, 'Prepares certified/unauthenticated document copies and returns originals to Bench Clerk.'),
    ('STENO',          'Steno Section',                  'COURT',    FALSE, 'Supports Civil Judgement, Crime Questioning, and Crime Judgement workflows.'),
    ('MISCELLANEOUS',  'Miscellaneous Section',          'COURT',    FALSE, 'Court-specific miscellaneous workflows with dedicated staff and physical tables.'),
    ('COURT_HALL',     'Court Hall',                     'COURT',    FALSE, 'Active hearing and judicial sitting custody location.'),
    ('RECORD_SECTION', 'Record Section',                 'COURT',    FALSE, 'Structured archival record management and disposed-case perusal handling.'),
    ('STORE_ROOM',     'Store Room',                     'COURT',    FALSE, 'Dedicated physical storage room for inactive bundles and case property.')
ON CONFLICT (type_code) DO NOTHING;

-- 5. Single District-Level Common Filing Section (not duplicated under courts)
INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level)
SELECT st.section_type_id, NULL, 'DIST-COMMON-FILING', 'Common Filing Section', 'DISTRICT'
FROM section_types st
WHERE st.type_code = 'COMMON_FILING'
ON CONFLICT (section_code) DO NOTHING;

-- 6. Document Types
INSERT INTO document_types (type_code, type_name, description)
VALUES
    ('PLAINT_PETITION',   'Plaint / Original Petition', 'Primary initiating pleading or petition.'),
    ('WRITTEN_STATEMENT', 'Written Statement / Counter',  'Defence pleading or counter-affidavit.'),
    ('NOTES_PAPER',       'Notes Paper / Docket Sheet',   'Chronological judicial notes and orders.'),
    ('ORDER_JUDGEMENT',   'Order / Judgement',            'Signed judicial order, decree, or judgement.'),
    ('DEPOSITION',        'Deposition / Evidence',        'Witness deposition or marked documentary evidence.'),
    ('WARRANT_SUMMONS',   'Summons / Warrant / Notice',   'Process issuance and service return record.'),
    ('VAKALAT_MEMO',      'Vakalatnama / Memo',           'Counsel appearance or procedural memo.'),
    ('ANNEXURE_MISC',     'Annexure / Miscellaneous Record', 'Supporting annexure or miscellaneous judicial paper.')
ON CONFLICT (type_code) DO NOTHING;

-- 7. Case Statuses
INSERT INTO case_statuses (status_code, status_name, is_terminal, display_order)
VALUES
    ('TEMP_REGISTERED',         'Temporarily Registered (Common Filing)', FALSE, 1),
    ('PENDING_SCRUTINY',        'Pending Scrutiny Verification',          FALSE, 2),
    ('ACTIVE_PENDING',          'Active / Pending Trial or Hearing',      FALSE, 3),
    ('REFERRED_TO_ADR',         'Referred to Mediation / Lok Adalat',     FALSE, 4),
    ('TRANSFER_IN_PROGRESS',    'Inter-Court Transfer In Progress',       FALSE, 5),
    ('DISPOSED',                'Disposed',                               TRUE,  6),
    ('ARCHIVED_IN_RECORDS',     'Archived in Record Section',             TRUE,  7),
    ('DESTRUCTION_APPROVED',    'Approved for Destruction',               TRUE,  8),
    ('DESTROYED_CERTIFIED',     'Destroyed Under Certificate',            TRUE,  9)
ON CONFLICT (status_code) DO NOTHING;

-- 8. Movement Statuses
INSERT INTO movement_statuses (status_code, status_name, is_active_transit, is_terminal)
VALUES
    ('IN_TRANSIT',          'In Transit (Awaiting Receipt Scan)',  TRUE,  FALSE),
    ('DISPATCHED_EXTERNAL', 'Dispatched to Other Destination',     TRUE,  FALSE),
    ('RECEIVED',            'Received & Custody Acknowledged',     FALSE, TRUE),
    ('RETURNED',            'Returned & Receipt Verified',         FALSE, TRUE),
    ('CANCELLED',           'Movement Cancelled Prior to Handoff', FALSE, TRUE)
ON CONFLICT (status_code) DO NOTHING;

-- 9. Movement Purposes
INSERT INTO movement_purposes (purpose_code, purpose_name, requires_expected_return)
VALUES
    ('INITIAL_FILING_FORWARD',  'Initial Filing Forward to Court Sealing',      FALSE),
    ('SCRUTINY_VERIFICATION',   'Forward to Scrutiny for Verification',         FALSE),
    ('BENCH_CUSTODY_HANDOFF',   'Forward to Bench Clerk Working Hub',           FALSE),
    ('COURT_HALL_HEARING',      'Court Hall Hearing Production',                TRUE),
    ('ADJOURNMENT_RETURN',      'Adjournment Return to Bench Clerk',            FALSE),
    ('COPY_PREPARATION',        'Copy Section Document Processing',             TRUE),
    ('STENO_PROCESSING',        'Steno Judgement / Questioning Processing',     TRUE),
    ('MISCELLANEOUS_ACTION',    'Miscellaneous Section Action',                 TRUE),
    ('ADR_REFERRAL_FORWARD',    'Mediation / Lok Adalat Referral Forward',      TRUE),
    ('RECORDS_REQUISITION',     'Temporary Send for Records Requisition',       TRUE),
    ('PDJ_CJM_TRANSMISSION',    'PDJ / CJM Transmission via Sheristadar',       TRUE),
    ('INTER_COURT_TRANSFER',    'Permanent Inter-Court Transfer (Scrutiny)',    FALSE),
    ('ARCHIVAL_STORAGE',        'Transfer to Record Section / Store Room',      FALSE),
    ('OTHER_EXTERNAL_DISPATCH', 'Dispatch to Authorised Other Destination',     TRUE)
ON CONFLICT (purpose_code) DO NOTHING;

-- 10. Confirmed Configurable Workflow Rules
INSERT INTO workflow_rules (
    rule_code, source_section_type_id, destination_section_type_id, purpose_id,
    requires_same_court, requires_authorisation_ref, notes
)
SELECT
    v.rule_code, src.section_type_id, dst.section_type_id, p.purpose_id,
    v.requires_same_court, v.requires_authorisation_ref, v.notes
FROM (
    VALUES
        ('CF_TO_SEALING',       'COMMON_FILING', 'SEALING',        'INITIAL_FILING_FORWARD', FALSE, FALSE, 'Common Filing Section dispatches new case bundle to selected court Sealing Section.'),
        ('SEALING_TO_SCRUTINY', 'SEALING',       'SCRUTINY',       'SCRUTINY_VERIFICATION',  TRUE,  FALSE, 'Court Sealing Section forwards to same court Scrutiny (Sheristadar).'),
        ('SCRUTINY_TO_BENCH',   'SCRUTINY',      'BENCH_CLERK',    'BENCH_CUSTODY_HANDOFF',  TRUE,  FALSE, 'Scrutiny forwards verified bundle with permanent number to Bench Clerk hub.'),
        ('BENCH_TO_COURTHALL',  'BENCH_CLERK',   'COURT_HALL',     'COURT_HALL_HEARING',     TRUE,  FALSE, 'Bench Clerk produces bundle for Court Hall hearing.'),
        ('COURTHALL_TO_BENCH',  'COURT_HALL',    'BENCH_CLERK',    'ADJOURNMENT_RETURN',     TRUE,  FALSE, 'Adjournment return from Court Hall back to Bench Clerk.'),
        ('BENCH_TO_COPY',       'BENCH_CLERK',   'COPY',           'COPY_PREPARATION',       TRUE,  FALSE, 'Bench Clerk forwards individual documents to Copy Section.'),
        ('COPY_TO_BENCH',       'COPY',          'BENCH_CLERK',    'ADJOURNMENT_RETURN',     TRUE,  FALSE, 'Copy Section returns original documents to Bench Clerk.'),
        ('BENCH_TO_STENO',      'BENCH_CLERK',   'STENO',          'STENO_PROCESSING',       TRUE,  FALSE, 'Bench Clerk forwards case file/papers to Steno Section.'),
        ('BENCH_TO_MISC',       'BENCH_CLERK',   'MISCELLANEOUS',  'MISCELLANEOUS_ACTION',   TRUE,  FALSE, 'Bench Clerk forwards to court Miscellaneous Section.'),
        ('BENCH_TO_RECORD',     'BENCH_CLERK',   'RECORD_SECTION', 'ARCHIVAL_STORAGE',       TRUE,  FALSE, 'Disposed case bundle transferred to Record Section.'),
        ('BENCH_TO_STORE',      'BENCH_CLERK',   'STORE_ROOM',     'ARCHIVAL_STORAGE',       TRUE,  FALSE, 'Physical transfer from Bench Clerk to Store Room.'),
        ('SCRUTINY_TRANSFER',   'SCRUTINY',      'SCRUTINY',       'INTER_COURT_TRANSFER',   FALSE, TRUE,  'Permanent inter-court transfer from sending Scrutiny to receiving Scrutiny.')
) AS v(rule_code, src_code, dst_code, purpose_code, requires_same_court, requires_authorisation_ref, notes)
JOIN section_types src ON src.type_code = v.src_code
JOIN section_types dst ON dst.type_code = v.dst_code
JOIN movement_purposes p ON p.purpose_code = v.purpose_code
ON CONFLICT (rule_code) DO NOTHING;
