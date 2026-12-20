-- Additive extension to schema v3; apply with a dedicated maintenance owner.
-- Collector and NOC v3 readers remain compatible. No automatic purge policy.
BEGIN;
DO $$ BEGIN
    IF current_database() NOT IN ('madn_telemetry','madn_telemetry_test')
        OR NOT EXISTS (SELECT 1 FROM telemetry.schema_version WHERE singleton AND version=3) THEN
        RAISE EXCEPTION 'Dedicated telemetry v3 required';
    END IF;
END $$;
CREATE TABLE telemetry.traffic_rollups (
    organization_id bigint NOT NULL,
    nas_id uuid NOT NULL,
    source text NOT NULL CHECK (source IN ('radius','routeros')),
    subscriber_key text NOT NULL,
    resolution_seconds integer NOT NULL CHECK (resolution_seconds IN (60,3600,86400)),
    bucket_utc timestamptz NOT NULL,
    samples bigint NOT NULL CHECK (samples >= 0),
    valid_intervals bigint NOT NULL CHECK (valid_intervals >= 0),
    repeated bigint NOT NULL CHECK (repeated >= 0),
    first bigint NOT NULL CHECK (first >= 0),
    gap bigint NOT NULL CHECK (gap >= 0),
    reset bigint NOT NULL CHECK (reset >= 0),
    unknown bigint NOT NULL CHECK (unknown >= 0),
    first_counter_at timestamptz,
    last_counter_at timestamptz,
    download_bytes numeric(39,0) CHECK (download_bytes >= 0),
    upload_bytes numeric(39,0) CHECK (upload_bytes >= 0),
    PRIMARY KEY (organization_id,nas_id,source,subscriber_key,resolution_seconds,bucket_utc),
    CHECK (samples = valid_intervals+repeated+first+gap+reset+unknown),
    CHECK ((valid_intervals=0 AND download_bytes IS NULL AND upload_bytes IS NULL AND first_counter_at IS NULL AND last_counter_at IS NULL)
        OR (valid_intervals>0 AND download_bytes IS NOT NULL AND upload_bytes IS NOT NULL AND first_counter_at IS NOT NULL AND last_counter_at > first_counter_at))
);
CREATE INDEX rollup_retention_window ON telemetry.traffic_rollups (organization_id,nas_id,source,bucket_utc,resolution_seconds);
CREATE TABLE telemetry.retention_windows (
    organization_id bigint NOT NULL,
    nas_id uuid NOT NULL,
    source text NOT NULL CHECK (source IN ('radius','routeros')),
    day_utc timestamptz NOT NULL,
    raw_samples bigint NOT NULL CHECK (raw_samples>=0),
    raw_polls bigint NOT NULL CHECK (raw_polls>=0),
    source_sha256 text NOT NULL CHECK (source_sha256 ~ '^[0-9a-f]{64}$'),
    refreshed_at timestamptz NOT NULL,
    raw_purged_at timestamptz,
    policy_version integer CHECK (policy_version > 0),
    preset text CHECK (preset IN ('hemat','standard','extended')),
    backup_sha256 text CHECK (backup_sha256 ~ '^[0-9a-f]{64}$'),
    restore_verified_at timestamptz,
    PRIMARY KEY (organization_id,nas_id,source,day_utc),
    CHECK (date_trunc('day',day_utc AT TIME ZONE 'UTC')=day_utc AT TIME ZONE 'UTC'),
    CHECK (raw_purged_at IS NULL OR (backup_sha256 IS NOT NULL AND restore_verified_at IS NOT NULL AND preset IS NOT NULL AND policy_version IS NOT NULL))
);
-- Shared ingestion / exclusive maintenance fencing prevents refresh races.
-- Purged source windows remain immutable; late spool data requires review.
CREATE FUNCTION telemetry.guard_retained_poll() RETURNS trigger LANGUAGE plpgsql
SECURITY DEFINER SET search_path=pg_catalog,telemetry AS $$
BEGIN
    PERFORM pg_advisory_xact_lock_shared(hashtextextended('telemetry-retention:'||NEW.organization_id||':'||NEW.nas_id||':'||NEW.source,0));
    IF EXISTS (SELECT 1 FROM telemetry.retention_windows w WHERE w.organization_id=NEW.organization_id
        AND w.nas_id=NEW.nas_id AND w.source=NEW.source AND w.raw_purged_at IS NOT NULL
        AND NEW.observed_at>=w.day_utc AND NEW.observed_at<w.day_utc+interval '1 day') THEN
        RAISE EXCEPTION 'Observation belongs to expired retention window' USING ERRCODE='P0001';
    END IF;
    RETURN NEW;
END $$;
REVOKE ALL ON FUNCTION telemetry.guard_retained_poll() FROM PUBLIC;
CREATE TRIGGER retained_poll_guard BEFORE INSERT ON telemetry.polls FOR EACH ROW EXECUTE FUNCTION telemetry.guard_retained_poll();
COMMENT ON TABLE telemetry.traffic_rollups IS 'Sampled traffic estimates; source isolated, quality retained, never billing/accounting ledger.';
COMMENT ON TABLE telemetry.retention_windows IS 'Immutable raw purge receipts, preserved independently from finance/audit/session history.';
COMMIT;
