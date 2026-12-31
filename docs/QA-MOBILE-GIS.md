# CT157 QA portal
POST /api/v1/mobile/{action} with JSON and Accept application/json. Login with phone and password via login. Supply Authorization Bearer token on remaining actions. Token TTL 3600 seconds. Logout via logout. All mobile actions remain gated to local/testing.

- home preserves the original Android payload. profile returns account fields.
- subscriptions, packages, invoices, payments, devices, tickets and notifications accept page (default 1) and limit (1–100). Responses include data, page and more.
- usage requires subscription_id. Up to 24 hours after the binding timestamp, newest first, speeds in bits/s and interval deltas in bytes.
- ticket accepts subject and body. thread accepts id. reply accepts id and body. read accepts notification id.
- dns accepts subscription_id and dns (Resolve only, Adblock, Family). checkout and payment-status accept subscription_id. These actions use QA simulation only. A simulated paid status does not affect the actual invoice list.

## QA operations
Apply migrations, then run scripts/import-qa-map.php via PHP with a private JSON list on stdin. Keys are id, coords (comma separated), odp, parent (existing ODP name), serial (unique or null). Refreshes matching IDs and preserves omitted rows. No login, subscriber or invoice creation. Imported labels use legacy IDs. Lines indicate parent links, not surveyed cable paths. RX requires unique fresh samples. Refresh via Segarkan RX.

Daily service madn-invoices-qa runs scripts/issue-invoices.php at 00:05 Asia/Jakarta. Separate madn-cycle-qa timer reconciles the two mock nodes and local callbacks. Run php scripts/qa-check-cycle.php and php scripts/qa-workspace.php in QA for rollback checks.
