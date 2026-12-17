-- Dedicated TimescaleDB installation only, before sample ingestion.
-- This conversion is an additional release gate, not an automatic startup action.
BEGIN;
DO $$ BEGIN
    IF current_database() NOT IN ('madn_telemetry','madn_telemetry_test') THEN
        RAISE EXCEPTION 'Not a dedicated telemetry database';
    END IF;
END $$;
CREATE EXTENSION IF NOT EXISTS timescaledb;
SELECT create_hypertable('telemetry.session_samples', by_range('observed_at', INTERVAL '1 day'), if_not_exists => TRUE);
COMMIT;
