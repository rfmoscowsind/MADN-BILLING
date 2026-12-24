-- Dedicated PostgreSQL telemetry database only. Never apply on core or AAA.
BEGIN;
DO $$ BEGIN
    IF current_database() NOT IN ('madn_telemetry','madn_telemetry_test') THEN
        RAISE EXCEPTION 'Not a dedicated telemetry database';
    END IF;
END $$;
CREATE SCHEMA telemetry;
CREATE TABLE telemetry.schema_version (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    version integer NOT NULL CHECK (version = 2)
);
INSERT INTO telemetry.schema_version(version) VALUES (2);
CREATE TABLE telemetry.polls (
    observed_at timestamptz NOT NULL,
    organization_id bigint NOT NULL CHECK (organization_id > 0),
    nas_id uuid NOT NULL,
    source text NOT NULL CHECK (source IN ('routeros','radius')),
    state text NOT NULL,
    reason text NOT NULL,
    freshness_ms bigint NOT NULL CHECK (freshness_ms BETWEEN 1000 AND 86400000),
    max_gap_ms bigint NOT NULL CHECK (max_gap_ms BETWEEN 1000 AND 86400000),
    payload_sha256 text NOT NULL CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
    session_count integer NOT NULL CHECK (session_count BETWEEN 0 AND 10000),
    received_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (organization_id, nas_id, source, observed_at),
    CHECK ((state = 'complete' AND reason = '') OR (state = 'partial' AND reason = 'incomplete')
        OR (state = 'error' AND reason IN ('timeout','unavailable','invalid') AND session_count = 0))
);
CREATE TABLE telemetry.session_samples (
    observed_at timestamptz NOT NULL,
    organization_id bigint NOT NULL,
    nas_id uuid NOT NULL,
    source text NOT NULL,
    session_key text NOT NULL CHECK (session_key ~ '^[A-Za-z0-9._:@-]{1,128}$'),
    subscriber_key text NOT NULL CHECK (subscriber_key ~ '^[A-Za-z0-9._:@-]{1,128}$'),
    uptime_seconds bigint CHECK (uptime_seconds >= 0),
    download_bytes bigint CHECK (download_bytes >= 0),
    upload_bytes bigint CHECK (upload_bytes >= 0),
    sampled_at timestamptz CHECK (sampled_at <= observed_at),
    started_at timestamptz CHECK (started_at <= observed_at),
    CHECK (sampled_at IS NULL OR started_at IS NULL OR sampled_at >= started_at),
    PRIMARY KEY (organization_id,nas_id,source,session_key,observed_at),
    FOREIGN KEY (organization_id,nas_id,source,observed_at)
        REFERENCES telemetry.polls (organization_id,nas_id,source,observed_at)
);
CREATE INDEX sample_by_poll ON telemetry.session_samples (organization_id,nas_id,source,observed_at);
CREATE INDEX sample_by_subscriber ON telemetry.session_samples (organization_id,subscriber_key,observed_at DESC);

-- Missing/stale/partial data is unknown, never offline.
CREATE VIEW telemetry.latest_poll AS
SELECT p.*,
    CASE WHEN p.observed_at > now() OR p.observed_at + p.freshness_ms * interval '1 millisecond' < now()
        THEN 'stale' ELSE 'fresh' END AS freshness,
    CASE WHEN p.state = 'complete' AND p.observed_at <= now()
        AND p.observed_at + p.freshness_ms * interval '1 millisecond' >= now()
        THEN 'observed' ELSE 'unknown' END AS observation_status
FROM (
    SELECT DISTINCT ON (organization_id,nas_id,source) *
    FROM telemetry.polls ORDER BY organization_id,nas_id,source,observed_at DESC
) p;

-- Ordered immutable raw data permits deterministic out-of-order replay.
-- No summing across sources or unknown intervals.
CREATE VIEW telemetry.session_intervals AS
WITH ordered AS (
    SELECT *,
        lag(observed_at) OVER w AS previous_at,
        lag(state) OVER w AS previous_state,
        lag(freshness_ms) OVER w AS previous_freshness_ms
    FROM telemetry.polls
    WINDOW w AS (PARTITION BY organization_id,nas_id,source ORDER BY observed_at)
), pairs AS (
    SELECT s.*, p.previous_at, p.max_gap_ms, p.freshness_ms, p.previous_freshness_ms, p.state, p.previous_state,
        CASE WHEN s.source='radius' THEN s.sampled_at ELSE coalesce(s.sampled_at,s.observed_at) END AS counter_at,
        CASE WHEN s.source='radius' THEN old.sampled_at ELSE coalesce(old.sampled_at,old.observed_at) END AS previous_counter_at,
        old.started_at AS previous_started_at,
        old.session_key AS previous_session, old.subscriber_key AS previous_subscriber,
        old.uptime_seconds AS previous_uptime, old.download_bytes AS previous_download,
        old.upload_bytes AS previous_upload
    FROM telemetry.session_samples s
    JOIN ordered p USING (organization_id,nas_id,source,observed_at)
    LEFT JOIN telemetry.session_samples old ON old.organization_id=s.organization_id AND old.nas_id=s.nas_id
        AND old.source=s.source AND old.session_key=s.session_key AND old.observed_at=p.previous_at
), classified AS (
    SELECT *,
        CASE
            WHEN state <> 'complete' THEN 'gap'
            WHEN previous_at IS NULL THEN 'first'
            WHEN previous_state <> 'complete' OR previous_session IS NULL
                OR observed_at - previous_at > max_gap_ms * interval '1 millisecond' THEN 'gap'
            WHEN previous_subscriber <> subscriber_key OR previous_started_at IS DISTINCT FROM started_at THEN 'reset'
            WHEN counter_at IS NULL OR previous_counter_at IS NULL
                OR observed_at - counter_at > freshness_ms * interval '1 millisecond'
                OR previous_at - previous_counter_at > previous_freshness_ms * interval '1 millisecond' THEN 'unknown'
            WHEN counter_at < previous_counter_at THEN 'reset'
            WHEN uptime_seconds IS NULL OR previous_uptime IS NULL OR download_bytes IS NULL OR upload_bytes IS NULL
                OR previous_download IS NULL OR previous_upload IS NULL THEN 'unknown'
            WHEN uptime_seconds < previous_uptime OR download_bytes < previous_download OR upload_bytes < previous_upload THEN 'reset'
            WHEN counter_at = previous_counter_at THEN
                CASE WHEN uptime_seconds=previous_uptime AND download_bytes=previous_download AND upload_bytes=previous_upload
                    THEN 'repeat' ELSE 'unknown' END
            WHEN counter_at - previous_counter_at > max_gap_ms * interval '1 millisecond' THEN 'gap'
            ELSE 'ok'
        END AS quality
    FROM pairs
)
SELECT organization_id,nas_id,source,session_key,subscriber_key,observed_at,previous_at,counter_at,previous_counter_at,quality,
    CASE WHEN quality='ok' THEN download_bytes-previous_download END AS download_delta_bytes,
    CASE WHEN quality='ok' THEN upload_bytes-previous_upload END AS upload_delta_bytes,
    CASE WHEN quality='ok' THEN extract(epoch FROM counter_at-previous_counter_at) END AS interval_seconds
FROM classified;
COMMIT;
