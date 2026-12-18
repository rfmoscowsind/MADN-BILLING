-- Apply to a dedicated v2 telemetry database, after 001 (and optional 002).
BEGIN;
DO $$ BEGIN
    IF current_database() NOT IN ('madn_telemetry','madn_telemetry_test')
        OR NOT EXISTS (SELECT 1 FROM telemetry.schema_version WHERE singleton AND version=2) THEN
        RAISE EXCEPTION 'Not a v2 telemetry database';
    END IF;
END $$;
CREATE TABLE telemetry.history_runs (
    run_id uuid PRIMARY KEY,
    organization_id bigint NOT NULL CHECK (organization_id > 0),
    nas_id uuid NOT NULL,
    source_fingerprint text NOT NULL CHECK (source_fingerprint ~ '^[0-9a-f]{64}$'),
    window_from timestamptz NOT NULL,
    window_until timestamptz NOT NULL,
    cursor_stop timestamptz NOT NULL,
    cursor_id bigint NOT NULL CHECK (cursor_id >= 0),
    complete boolean NOT NULL DEFAULT false,
    rows_scanned bigint NOT NULL DEFAULT 0 CHECK (rows_scanned >= 0),
    evidence_inserted bigint NOT NULL DEFAULT 0 CHECK (evidence_inserted BETWEEN 0 AND rows_scanned),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK (window_until > window_from AND window_until-window_from <= interval '7 days'),
    CHECK (cursor_stop >= window_from AND cursor_stop < window_until)
);
CREATE TABLE telemetry.closed_session_evidence (
    organization_id bigint NOT NULL CHECK (organization_id > 0),
    nas_id uuid NOT NULL,
    record_key text NOT NULL CHECK (record_key ~ '^[0-9a-f]{64}$'),
    session_key text NOT NULL CHECK (session_key ~ '^[0-9a-f]{64}$'),
    subscriber_key text NOT NULL CHECK (subscriber_key ~ '^[0-9a-f]{64}$'),
    evidence_sha256 text NOT NULL CHECK (evidence_sha256 ~ '^[0-9a-f]{64}$'),
    started_at timestamptz NOT NULL,
    stopped_at timestamptz NOT NULL CHECK (stopped_at >= started_at),
    updated_at timestamptz CHECK (updated_at >= started_at),
    duration_seconds bigint CHECK (duration_seconds >= 0),
    download_bytes bigint CHECK (download_bytes >= 0),
    upload_bytes bigint CHECK (upload_bytes >= 0),
    terminate_cause text NOT NULL CHECK (terminate_cause IN (
        'unknown','other','user-request','lost-carrier','lost-service','idle-timeout',
        'session-timeout','admin-reset','admin-reboot','port-error','nas-error','nas-request',
        'nas-reboot','port-unneeded','port-preempted','port-suspended','service-unavailable',
        'callback','user-error','host-request','supplicant-restart','reauthentication-failure',
        'port-reinit','port-disabled')),
    received_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (organization_id,nas_id,record_key,evidence_sha256)
);
CREATE INDEX closed_history_by_subscriber ON telemetry.closed_session_evidence
    (organization_id,nas_id,subscriber_key,stopped_at DESC);
-- One row per source accounting record, never sum conflicting revisions.
-- Source-reported closure is not proof of a physical disconnect.
CREATE VIEW telemetry.closed_sessions AS
SELECT organization_id,nas_id,record_key,
    count(*) AS evidence_versions,
    CASE WHEN count(*)=1 THEN 'reported' ELSE 'conflict' END AS quality,
    CASE WHEN count(*)=1 THEN min(session_key) END AS session_key,
    CASE WHEN count(*)=1 THEN min(subscriber_key) END AS subscriber_key,
    CASE WHEN count(*)=1 THEN min(started_at) END AS started_at,
    CASE WHEN count(*)=1 THEN min(stopped_at) END AS stopped_at,
    CASE WHEN count(*)=1 THEN min(updated_at) END AS updated_at,
    CASE WHEN count(*)=1 THEN min(duration_seconds) END AS duration_seconds,
    CASE WHEN count(*)=1 THEN min(download_bytes) END AS download_bytes,
    CASE WHEN count(*)=1 THEN min(upload_bytes) END AS upload_bytes,
    CASE WHEN count(*)=1 THEN min(terminate_cause) END AS terminate_cause
FROM telemetry.closed_session_evidence
GROUP BY organization_id,nas_id,record_key;
ALTER TABLE telemetry.schema_version DROP CONSTRAINT schema_version_version_check;
UPDATE telemetry.schema_version SET version=3 WHERE singleton;
ALTER TABLE telemetry.schema_version ADD CONSTRAINT schema_version_version_check CHECK (version=3);
COMMIT;
