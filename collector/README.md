# Read-only network collector

This Go service runs in the collector LXC and writes observations to the separate TimescaleDB instance. It has no inbound listener and does not change router, ACS, or OLT configuration.

## Sources

- RouterOS API: active PPP sessions and simple-queue counters, sampled every 10 seconds by default. Per-sample usage is the non-negative counter delta; counter resets are flagged and do not create negative usage.
- GenieACS NBI: device serial, product class, manufacturer, and last inform, sampled every 60 seconds by default.
- Global/VSOL family: authenticated HTTP(S) read-only pages, sampled every 300 seconds by default. GLOBAL_OLT_PONS is the comma-separated list of PON indices to read.
- HSGQ: SNMP v1/v2c read-only walks for status, serial, optional reason and optical values, sampled every 300 seconds by default. Optical scaling must match the configured MIB/device profile.

The polling intervals are read from collector_settings and refreshed every 10 seconds. Valid range is 5–3600 seconds. Missing or stale telemetry is not converted into an offline state.

## Configuration

Copy config.env.example to /etc/madn-collector/collector.env on the collector host, then fill private values there. Never commit a live environment file. The PostgreSQL DSN uses client-certificate authentication and sslmode=verify-full.

The collector requires a dedicated RouterOS user with only read,api, scoped to the collector address; an ACS NBI account with read access; an OLT read-only account; and an SNMP read-only community. Store all credentials in the root-owned environment file.

## Install and verify

The systemd unit is systemd/madn-collector.service. Run one collection pass with:

    madn-collector --once

Apply the Timescale schema with:

    madn-collector --migrate

Production rollout is gated on per-vendor fixtures, live source readback, retention verification, and the application read path. This collector is not a provisioning service.
