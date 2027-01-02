# R06 • Optical history and inventory

Admin POST /admin/operations/onu accepts olt, pon, onu, serial. Reject stale or mismatched current slot identity. Current readings include RX ONU, TX ONU and RX at the OLT if reported. samples covers 24 hours, filtering offline and invalid optical readings to null. events returns up to three adjacent online → offline transitions within 30 days for the same slot and serial, separated by at most 15 minutes. Missing observations are not failures. The graph shows received power in dBm, not calculated path loss.

ACS lookup requires a single serial match. The existing refresh endpoint returns snapshot rows, failure flag and timestamp for JSON refresh requests. The router inventory separates queues and PPPoE. No provisioning or schema changes.

QA: compare the three chart windows against the source, verify offline and empty periods, switch inventory segments, open a matched serial from ACS, test wrong serial 404 and customer 403, desktop and 390px mobile. Roll back PHP, routes, resources and Vite manifest together.

Global/VSOL metadata: see [QA Global collector](QA-GLOBAL-COLLECTOR.md). Current status is separate from historical reason and unverified raw device timestamps. The OLT list/detail includes reconciliation state, optical observation time, uptime when online and candidate-only ACS/legacy usernames. Confirmed PPPoE session state requires unique existing binding and a fresh successful router snapshot. Event times are observation bounds; duplicates are suppressed from current incident counts. No automatic binding.
