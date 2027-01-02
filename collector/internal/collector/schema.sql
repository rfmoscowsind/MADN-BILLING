CREATE TABLE IF NOT EXISTS collector_settings (
    name text PRIMARY KEY,
    interval_seconds integer NOT NULL CHECK (interval_seconds BETWEEN 5 AND 3600),
    updated_at timestamptz NOT NULL DEFAULT now()
);
INSERT INTO collector_settings (name, interval_seconds) VALUES
    ('routeros', 10), ('acs', 60), ('olt_global', 60), ('olt_hsgq', 300)
ON CONFLICT (name) DO NOTHING;

CREATE TABLE IF NOT EXISTS collector_status (
    name text PRIMARY KEY,
    last_attempt_at timestamptz NOT NULL,
    last_success_at timestamptz,
    row_count integer NOT NULL DEFAULT 0,
    last_error_code text,
    duration_ms integer NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS traffic_samples (
    sampled_at timestamptz NOT NULL,
    source_key text NOT NULL,
    identity text NOT NULL,
    method text NOT NULL,
    source_id text NOT NULL,
    target text,
    tx_bytes bigint NOT NULL,
    rx_bytes bigint NOT NULL,
    tx_bps bigint,
    rx_bps bigint,
    tx_delta bigint,
    rx_delta bigint,
    uptime_seconds bigint,
    online boolean,
    disconnect_reason text,
    quality text NOT NULL DEFAULT 'ok',
    PRIMARY KEY (sampled_at, source_key)
);
SELECT create_hypertable('traffic_samples', 'sampled_at', chunk_time_interval => INTERVAL '1 day', if_not_exists => TRUE);
CREATE INDEX IF NOT EXISTS traffic_samples_latest_idx ON traffic_samples (source_key, sampled_at DESC);

CREATE TABLE IF NOT EXISTS olt_samples (
    sampled_at timestamptz NOT NULL,
    olt_id text NOT NULL,
    vendor text NOT NULL,
    pon_id integer NOT NULL,
    onu_id integer NOT NULL,
    serial text,
    status text NOT NULL DEFAULT 'unknown',
    raw_status text,
    rx_onu_dbm double precision,
    tx_onu_dbm double precision,
    rx_olt_dbm double precision,
    reason text,
    quality text NOT NULL DEFAULT 'ok',
    PRIMARY KEY (sampled_at, olt_id, pon_id, onu_id)
);
ALTER TABLE olt_samples ADD COLUMN IF NOT EXISTS details jsonb;
ALTER TABLE olt_samples ADD COLUMN IF NOT EXISTS uptime_seconds bigint;
ALTER TABLE olt_samples ADD COLUMN IF NOT EXISTS optical_sampled_at timestamptz;
SELECT create_hypertable('olt_samples', 'sampled_at', chunk_time_interval => INTERVAL '1 day', if_not_exists => TRUE);
CREATE INDEX IF NOT EXISTS olt_samples_latest_idx ON olt_samples (olt_id, pon_id, onu_id, sampled_at DESC);
CREATE INDEX IF NOT EXISTS olt_samples_serial_idx ON olt_samples (serial, sampled_at DESC);

CREATE TABLE IF NOT EXISTS acs_samples (
    sampled_at timestamptz NOT NULL,
    serial text NOT NULL,
    product_class text,
    manufacturer text,
    last_inform timestamptz,
    quality text NOT NULL DEFAULT 'ok',
    PRIMARY KEY (sampled_at, serial)
);
ALTER TABLE acs_samples ADD COLUMN IF NOT EXISTS pppoe_candidates jsonb;
SELECT create_hypertable('acs_samples', 'sampled_at', chunk_time_interval => INTERVAL '1 day', if_not_exists => TRUE);
CREATE INDEX IF NOT EXISTS acs_samples_latest_idx ON acs_samples (serial, sampled_at DESC);

SELECT add_retention_policy('traffic_samples', INTERVAL '6 months', if_not_exists => TRUE);
SELECT add_retention_policy('olt_samples', INTERVAL '6 months', if_not_exists => TRUE);
SELECT add_retention_policy('acs_samples', INTERVAL '6 months', if_not_exists => TRUE);
