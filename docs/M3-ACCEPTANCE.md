# M3 application acceptance — 18 December 2026

This is a historical application-slice report. See [the 20 December cumulative QA report](QA-FULL-COMPLETION-20261220.md) for newer TimescaleDB, Go race, restore and compatibility evidence; older pending items below describe this report's original checkpoint.

This review covers the authorized NOC workspace, cached CPE snapshot reader and optical scenario calculator. It records isolated QA of the application source. Publication, deployment, live-device acceptance and completion of the broader M3 roadmap remain separate states.

## Implemented scope

| Slice | Implemented behavior | Limits |
| --- | --- | --- |
| NOC | Organization/permission/NAS/binding checks; confirmed ownership windows; separate RADIUS/RouterOS observations; sampled traffic and reported closed-session history; exact decimal counters; private Go query process; bounded poll sequencing; Vue filters, pagination and manual refresh | No fabricated online/offline state; no combining overlapping counters; no supported-customer capacity claim |
| CPE | GET-only GenieACS cache reads for the confirmed device; fresh serial/username correlation; allowlisted metadata; explicit WAN profile; per-field timestamps and quality; active identity recheck after response | Disabled by default; no device refresh/tasks; actual model/profile and live ACS acceptance remain pending; no OLT adapter |
| Optical | PLC 1:N and custom FBT ratios; cascades; output/link loss; full insertion versus ideal-plus-excess; directional wavelength-specific budgets; receiver limits/reserve; endpoint OPM comparison; independent scenario baseline | Pure calculation, no database persistence or live topology mutation; full GIS and incident correlation remain future slices |

No core database migration, new application dependency or persistent service is introduced by these application slices. Private QA browser dependencies and certificates are outside the repository. The frontend uses existing session and request conventions.

## Observed verification

All execution used an authorized isolated LXC, synthetic data and a private PostgreSQL instance. No GitHub Actions or production/customer records were used.

| Verification | Result |
| --- | --- |
| Full PHP application suite after review fixes | **225 tests, 4,372 assertions, no skips**, 103.610 seconds |
| PHP formatter | **112 files pass** |
| Go collector and query bridge | **22 tests, no skips**; module verification, vet and build pass; includes real PostgreSQL integrations and bounded-query/view parity |
| API contract | **104 operations** matched application routes; **850 local references** resolved |
| Vue | Typecheck and production build pass; 63 modules; JavaScript 273.88 kB / 76.97 kB gzip, CSS 16.21 kB / 3.37 kB gzip |
| NOC browser flow | **10 checks pass**, actual synthetic-owner login and synthetic NOC GET responses; desktop and 400px mobile; zero unhandled JavaScript errors |
| CPE/optical browser flow | **9 checks pass**, actual login and actual optical POST calculations; only NOC/CPE GET responses are synthetic; desktop and 400px mobile; zero unhandled JavaScript errors |
| CPE actual HTTPS transport | **8 cases pass** against a temporary loopback TLS server with a fixture-only certificate; no device or database connections |

The final PHP run includes the existing business application regressions, NOC process and PostgreSQL integration, 63 CPE reader cases, ten scoped CPE API cases, nine optical domain tests and four optical API tests. The optical API tests confirm that calculations do not write business tables or contact external services.

Commands used include `php vendor/bin/phpunit`, `php vendor/bin/pint --test`, `npm run typecheck`, `npm run build`, and, in the collector module, `go test -count=1 -json ./...`, `go mod verify`, `go vet ./...` and `go build ./...`. Browser and TLS exercises are private acceptance fixtures, separate from the shipped application.

## Findings resolved during review

- Traffic previously sequenced an entire poll history before applying the requested range. It now sequences the window plus its predecessor without hiding failed, partial or empty polls. A synthetic 30-day stream had 43,199 polls; an approximately six-hour request sequenced 362 rows. This verifies bounded historical work, not production throughput.
- Subprocess output and deadline checks were exercised with real child processes. Invalid, oversized or failed responses remain unavailable results without private stderr or connection details.
- CPE now uses an explicit cURL transport and a capped writable sink. A fresh HTTPS observation succeeded; untrusted TLS, redirects, declared oversize, unknown-length oversize and chunked oversize were rejected. Deliberately trickled headers and bodies failed after approximately 5.01 and 5.04 seconds of reader time. The test harness allowed scheduling overhead and does not claim a hard real-time guarantee.
- CPE rejects extra query parameters and any nonempty request body. A released, cancelled or changed binding cannot expose an earlier response.
- Changing optical direction or wavelength clears channel-specific transmitter/receiver settings, losses and OPM values while preserving topology and the independent baseline. Values must be entered for the new channel.
- The browser confirmed the explicit insertion example `8 − 7 − 1.5 − 8.3 = −8.8 dBm`; adding one dB of loss changed the active scenario to `−9.8 dBm` while its baseline stayed unchanged. Invalid FBT ratios produced a real server-side 422 response.

## Remaining gates and work

| Item | Remaining requirement |
| --- | --- |
| TimescaleDB | Actual extension/hypertable regression and query plans on the approved runtime |
| CHR | Approved read-only HTTPS access and real counter/session/direction acceptance on the existing lab |
| CPE live acceptance | Verified model/firmware, exact WAN paths, identity correlation and cached read on an authorized device |
| OLT | Model-specific adapter with verified OLT/PON/ONU indexing, units, direction, scaling and unavailable-value sentinels |
| Full GIS | Persisted enclosures, ports, components, fiber routes and scoped service assignments; lifecycle and audit behavior |
| Incident correlation | Verified topology/service mapping plus time-bounded observation evidence; no guaranteed diagnosis |
| Operations | Retention, sustained/concurrent load, capacity, deployment acceptance and Go race testing with the required toolchain |

Details and contracts: [NOC application](NOC-APPLICATION.md), [NOC query semantics](NOC-QUERIES.md), [CPE snapshots](CPE-SNAPSHOTS.md), [optical scenarios](OPTICAL-SCENARIOS.md), and [OpenAPI](../contracts/openapi.yaml).
