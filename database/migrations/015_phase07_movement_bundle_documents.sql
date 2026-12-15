-- Migration 015: Phase 07 Bundle Movement Document Snapshot Association
-- Preserves exact snapshot of physically present bundle documents that travel with a CASE_BUNDLE dispatch
-- so independent detached/absent documents remain excluded from bundle movement and custody updates.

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
