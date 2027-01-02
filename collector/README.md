# Read-only network collector

This Go service runs in the collector LXC and writes observations to the separate TimescaleDB instance. It has no inbound listener and does not change router, ACS, or OLT configuration.

## Sources

- RouterOS API: active PPP sessions and simple-queue counters, sampled every 10 seconds by default. Per-sample usage is the non-negative counter delta; counter resets are flagged and do not create negative usage.
- GenieACS NBI: device serial, product class, manufacturer, and last inform, sampled every 60 seconds by default.
- Global/VSOL family: authenticated HTTP(S) read-only status/auth pages every 60 seconds by default, optics every 300 seconds. GLOBAL_OLT_PONS is the comma-separated list of PON indices to read. Preserve observation time, vendor phase, historical reason, model/profile, admin/OMCC state, raw device dates and raw alive time. Only SN-mode auth info is a serial; no passwords/LOIDs are retained. Optical cache carries its real sample timestamp and is invalidated on missing/failed observation, offline state or changed serial.
- HSGQ: SNMP v1/v2c read-only walks for status, serial, optional reason and optical values, sampled every 300 seconds by default. Optical scaling must match the configured MIB/device profile.

The polling intervals are read from collector_settings and refreshed every 10 seconds. Valid range is 5–3600 seconds. Existing settings are preserved: after schema migration in isolated QA, explicitly set olt_global to 60 after measuring device latency and errors; leave HSGQ at 300. Missing or stale telemetry is not converted into an offline state. ACS projects only standard username parameter paths and their timestamps; candidates are evidence, not confirmed binding.

## Configuration

Copy config.env.example to /etc/madn-collector/collector.env on the collector host, then fill private values there. Never commit a live environment file. The PostgreSQL DSN uses client-certificate authentication and sslmode=verify-full.

The collector requires a dedicated RouterOS user with only read,api, scoped to the collector address; an ACS NBI account with read access (existing isolated private-IP NBI without authentication requires explicit ACS_ALLOW_UNAUTHENTICATED=true); an OLT read-only account; and an SNMP read-only community. Store all credentials in the root-owned environment file.

## Install and verify

The systemd unit is systemd/madn-collector.service. Run one collection pass with:

    madn-collector --once

Apply the Timescale schema with:

    madn-collector --migrate

Production rollout is gated on per-vendor fixtures, live source readback, retention verification, and the application read path. This collector is not a provisioning service.

Existing appliances with a self-signed certificate or missing SAN can use an operator-provisioned exact leaf SHA256 GLOBAL_CERT_SHA256. A configured pin is verified even if the generic TLS verification switch is false; cross-origin redirects are rejected. Do not disable validation to work around a mismatched pin.
