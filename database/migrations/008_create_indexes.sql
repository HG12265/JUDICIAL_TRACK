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
