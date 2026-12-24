-- Retained v1 to v2 upgrade. Stop collectors, back up, and rehearse restore first.
-- Existing source timestamps stay NULL: no fabricated RADIUS sample time.
BEGIN;
DO $$ BEGIN
    IF current_database() NOT IN ('madn_telemetry','madn_telemetry_test','madn_telemetry_v1_test')
        OR NOT EXISTS (SELECT 1 FROM telemetry.schema_version WHERE singleton AND version=1) THEN
        RAISE EXCEPTION 'Not a retained v1 telemetry database';
    END IF;
END $$;
LOCK TABLE telemetry.polls, telemetry.session_samples IN ACCESS EXCLUSIVE MODE;
ALTER TABLE telemetry.session_samples ADD COLUMN sampled_at timestamptz CHECK (sampled_at <= observed_at);
ALTER TABLE telemetry.session_samples ADD COLUMN started_at timestamptz CHECK (started_at <= observed_at);
ALTER TABLE telemetry.session_samples ADD CONSTRAINT sample_time_order CHECK (sampled_at IS NULL OR started_at IS NULL OR sampled_at >= started_at);
DROP VIEW telemetry.session_intervals;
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
ALTER TABLE telemetry.schema_version DROP CONSTRAINT schema_version_version_check;
UPDATE telemetry.schema_version SET version=2 WHERE singleton;
ALTER TABLE telemetry.schema_version ADD CONSTRAINT schema_version_version_check CHECK (version=2);
COMMIT;
