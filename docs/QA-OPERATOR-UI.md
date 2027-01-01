# Operator UI QA · R06 / M3.1
Admin operations traffic now includes target, up_bytes and down_bytes (raw queue counters, not monthly usage). Customer and plan fields require a device binding. GIS points exposes ont_serial on local imported customer overlays for exact ACS inventory matching. Existing admin authorization applies. No migrations. Local payment, isolation and DNS adapters remain local. Admin tools are under settings.

Regression checks on isolated QA:
- Sign in as admin and customer. Neither sidebar should have a lab entry. Admin settings must open local tools.
- Open Trafik, check queue rows and toggle Download to ascending. Do not infer online status from missing data.
- In GIS search for an imported customer, open the result and check the four telemetry fields at desktop and 390px. Unknown serial or ACS should show a dash.
- Rollback by restoring prior PHP, resources and Vite manifest together with the previous hashed assets.
