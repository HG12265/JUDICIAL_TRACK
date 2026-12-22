-- Migration: 026_widen_transfer_status.sql
-- Purpose: Widen court_transfers.transfer_status to VARCHAR(40) to fit IN_TRANSIT_TO_DESTINATION_COURT (31 chars).
ALTER TABLE court_transfers
    ALTER COLUMN transfer_status TYPE VARCHAR(40);
