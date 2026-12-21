# Delivery plan and acceptance gates
Scope frozen 2026-12-15. This is a suggested implementation order, not release authorization. No live network changes until explicit operator approval. Every milestone has a working slice rather than placeholder folders. Record actual evidence in PRs.

| Slice | Deliverable | Depends on | Exit checks |
|---|---|---|---|
| M0.1 | Laravel/Vue baseline, env examples, CI local tests, core PostgreSQL migration | none | reproducible local start, no secrets, health endpoint, real PG integration |
| M0.2 | organization-aware users, roles/scope, auth, audit, phone registration/admin binding | M0.1 | cross-account tests, session/recovery tests, permission deny default |
| M1.1 | accounts/locations/subscriptions, product and installation order, basic UI | M0.2 | multi-location/service, versioned product, isolated fixtures |
| M1.2 | billing calendar, invoices, hold/resume engine, discounts | M1.1 | month-end/grace/proration tests, duplicate scheduler, service isolation |
| M1.3 | checkout, manual payment verification, TriPay sandbox adapter, finance dashboard | M1.2 | callback signature/race/duplicates/excess/refund and combined payment tests; reconcile ledger |
| M2.1 | NAS capability inventory, IPAM, external profile mapping | M1.1 | synthetic/lab discovery, fixed IP uniqueness, no unmanaged config edits |
| M2.2 | durable outbox, dual-write projection + readback, isolation/reactivation | M1.3 + M2.1 | version race/retry/failure, local auth precedence, test PPP/IPoE security, active session restriction and walled garden |
| M2.3 | Migration Center and smart binding, legacy dry-run | M2.1 | unbound filter, conflict/stale match tests, mapping and balance reconciliation |
| M3.1 | Go collector, Timescale schema, status/traffic/accounting | M2.1 | bounded polling, gap/reset/dedup/spool and load tests |
| M3.2 | GenieACS + OLT vendor adapters and binding correlation | M3.1 + M2.3 | model-specific fixtures, directional optics, stale/unknown, read-only verified |
| M3.3 | GIS, optical calculator, incident correlation | M3.2 | arbitrary valid topology, port constraints, scenario isolation |
| M4.1 | Customer portal, notifications, helpdesk, work orders/assets | M1.3 + M2.2 | scope tests, attachment security, FCM/realtime resync, template/delivery failure |
| M4.2 | Android client, diagnostics, DNS profile, booster | M4.1 + M3.2 | network-bound speedtest, no reconnect, expiry returns current base policy |
| M4.3 | Hotspot vouchers and trial | M2.2 + M1.3 | quota/time/cooldown and aggregate cap enforced, pay-only access |
| M5 | security review, capacity benchmark, backup restore and staged migration | required slices | documented gates below, explicit approval |

## Mandatory production gates
- Product decisions closed: billing first period/anchor, resume default and rounding, trial scope/direction, actual gateway fees and callback contract, permissions and management adapter support.
- Correctness: money in integer IDR, exact allocations, immutable invoice snapshots, duplicate and concurrent actions, manual refunds, no unexpected holds cleared. PostgreSQL tests, not SQLite only.
- AAA: RouterOS local precedence, independent RADIUS failover/Reject handling, stale revocation, reconnect, isolated access/payment, IPv4/IPv6 anti-spoof, queue compatibility, session/counter accuracy. Do not claim automatic local fallback.
- Collector: model/firmware fixture comparison; observe bounded periodic load in lab, stale and outage handling, no read-side configuration changes. Verify serial correlation before production bindings.
- Security: object scope, MFA/recovery, webhook, rate limits, credential encryption, private management, attachments and public repo secret scan.
- Capacity: representative current workload and target growth, measure p95/p99, CPU/RAM/storage IOPS, DB pool waits, queue age, collector jitter and missingness; no invented user capacity.
- Backup: independent core/AAA/telemetry backup, WAL/PITR where appropriate, offsite, documented RPO/RTO, actual restore/reconciliation test. LXC split is not HA alone.
- Migration: inventory legacy fields/read-only export, mapping with counts and balances, synthetic rehearsal, staged shadow read and explicit binding, sample reconcile, verified backup and rollback, pilot cohort then controlled cutover. Preserve existing IP/session/profile where possible; no mass reconnect. Stop on discrepancies. Existing database adoption requires explicit approval.
- Release: inspect exact commit, migrations, config diff, test results, monitoring and rollback; production deployment requires final operator approval; the V2 isolated staging deployment is already authorized after its quality, backup and rollback gates.

## Task template for AI
Title: [slice] one user-visible outcome.
Requirements: PRD IDs and module section.
Scope: paths and dependencies, no unrelated features.
Contract: inputs/outputs, ownership, state transitions, permissions, failure modes.
Acceptance: concrete happy path, boundary/race/retry and negative tests.
Deliver: smallest working diff, migrations if needed, API contract, UI states, test commands/results, rollback notes, known limitations.
Status: planned / implemented / verified / deployed (independent). Never report success without evidence.

## Historical first task

This bootstrap instruction is retained as history. The authorized V2 run uses the cumulative acceptance ledger and continues through M0–M3.1 and approved UI/staging gates; it does not stop at the original first slice.

M0.1 only: inspect repo and choose supported Laravel/PG/Node versions compatible with environment; initialize minimal running application with real PostgreSQL test configuration, local setup instructions and CI checks. Do not create all domain models/controllers at once. M0.2 follows after review. No production credentials, no deployment, no dependency on legacy DB for initial tests.
