# Aggregation-only scheduling example

Use this only after the maintenance binary, isolated restore, permissions and capacity gates pass. This source example installs nothing. The private JSON configuration names one approved organization/NAS/source, the approved preset and policy version, a verified storage budget, and **`"purge": false`**. The private environment file contains only the maintenance DSN. Both files must be readable only by the maintenance service account.

`madn-telemetry-aggregate.service`:

```ini
[Unit]
Description=Aggregate the previous completed UTC telemetry day

[Service]
Type=oneshot
User=madn-telemetry-maintenance
Group=madn-telemetry-maintenance
EnvironmentFile=/etc/madn/telemetry-maintenance.env
ExecStart=/bin/sh -ec 'exec /opt/madn/bin/telemetry-maintain --config /etc/madn/telemetry-maintenance.json --day "$(date -u -d yesterday +%%F)"'
UMask=0077
NoNewPrivileges=yes
PrivateTmp=yes
ProtectHome=yes
ProtectSystem=strict
```

`madn-telemetry-aggregate.timer`:

```ini
[Unit]
Description=Schedule completed UTC telemetry aggregation

[Timer]
OnCalendar=*-*-* 00:15:00 UTC
Persistent=true
Unit=madn-telemetry-aggregate.service

[Install]
WantedBy=timers.target
```

Use a separate reviewed configuration/service for each stream. A persistent timer runs one missed invocation; it does not enumerate all missed days. After downtime, explicitly aggregate every missing completed UTC day in chronological order, including empty days, and inspect each receipt. Late raw data can be re-aggregated while the window remains unpurged. Purge is a separate reviewed operation that additionally requires an actual restored database matching the source, the approved retention age, and the capacity gate. Never enable purge in this timer configuration.
