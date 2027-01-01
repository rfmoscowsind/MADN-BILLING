# R03 / R06 • QA dashboards

Ringkasan and NOC read /admin/operations/noc every 15 seconds when visible. WAN uses receive and transmit byte counters, not simple queues. The 10-minute buffer is independent of Timescale queue accounting. Rates are decimal Mbps. Discontinuities, resets, missing and stopped interfaces have no rate. Aggregate sums available rates only. An interface reporting running does not prove internet reachability. OLT transitions use consecutive online/offline observations within 15 minutes, latest five within 24 hours. Accounts without unique serial matches show device identity.

Billing requests the selected WIB month's existing /billing/report separately from POST /admin/operations/finance (admin session and CSRF). The latter provides all-period receivables, up to eight pending invoices and five ledger payments. No imported customer payment history is added to this ledger.

Local QA only: create a private mode 0600 storage/app/private/wan-links.json mapping verified RouterOS interface names to distinct display labels. Use one layer per WAN path. No credentials in this file. The existing read-only router integration must be configured. Run php scripts/qa-wan-test.php, then php scripts/qa-wan.php twice 15 seconds apart. Install the following service and timer as madn-wan-qa.service and madn-wan-qa.timer after substituting the QA user and working directory. State is atomically replaced in storage/app/private/wan-state.json. To roll back disable and stop the timer, remove both units, daemon-reload, then restore previous PHP, routes, resources and Vite manifest.

```ini
[Unit]
Description=MADN QA WAN observation
[Service]
Type=oneshot
User=<qa-user>
WorkingDirectory=<qa-directory>
ExecStart=/usr/bin/php scripts/qa-wan.php
NoNewPrivileges=yes
TimeoutStartSec=12

```
```ini
[Unit]
Description=Refresh billing QA WAN counters
[Timer]
OnBootSec=20s
OnUnitActiveSec=15s
AccuracySec=1s
[Install]
WantedBy=timers.target
```
