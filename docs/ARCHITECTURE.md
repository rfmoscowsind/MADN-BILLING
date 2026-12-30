# Architecture
Target design; not deployed. Keep simplest structure that enforces PRD invariants.

## Repository layout (proposed, create only when slice needs it)
```text
AGENTS.md
README.md
docs/
app/                 Laravel core, use conventional controllers/models/policies/jobs
  Domain/            group business actions by module as complexity warrants
routes/api.php
database/migrations/ core schema
resources/js/        Vue 3 + TypeScript; admin/customer/technician routes
tests/               unit/feature/integration
collector/           Go module, cmd/collector, internal adapters and ingest
contracts/           OpenAPI YAML when first endpoints implemented
infra/               LXC/service templates, migrations for AAA/telemetry, runbooks
mobile/              Android client when portal API stable
```
No empty scaffolding directories or generic repository/service layers just for this plan. Follow native framework patterns and current repo conventions. Keep UI and core in one app initially; Android framework decision later.

## Runtime and ownership
| Component | Owns | Dependencies |
|---|---|---|
| Laravel Octane + Vue | business logic, REST, portal | core PG, Redis nonauthoritative |
| Laravel Horizon/scheduler/provisioner | outbox dispatch, billing jobs, target mutations | core, scoped NAS/AAA adapters |
| Core PostgreSQL + PostGIS | customer, subscription, invoice, payment, desired policy, topology | independent instance/LXC |
| FreeRADIUS + separate PostgreSQL | AAA projection, accounting | local usable policy; no core HTTP per auth |
| Go collector | read-only observations | scoped device reads, telemetry |
| TimescaleDB instance | time-series observations and aggregates | separate from core/AAA |
| Redis | cache, ephemeral presence, session/queue | failure must not lose committed business events |
| GenieACS + MongoDB existing | CPE management | access via NBI API only |
| Reverb, FCM | realtime and push | durable inbox and REST resync |
| R2 private bucket | attachments/documents | scoped signed download, content validation |
| Prometheus/Grafana | service health | metrics, no customer secrets in labels |

Separate DB instances/LXCs; separate physical failure domains for real HA, not just containers. Dev may consolidate. Proxmox LXC planned, no Kubernetes/Kafka. M0.1 engineering baseline selected 2026-12-30: Laravel 13.17+ on PHP 8.4 (Debian 13), Vue 3.5, Vite 8.4, TypeScript 7.1, Node.js 24 LTS, and core PostgreSQL 17. The Step 00 CTs are Debian 12 and are not the runtime target until upgraded or rebuilt; M0.1 is not a deployment. Use IDR integer amounts, UTC instants plus Asia/Jakarta calendar policy, UUID/public opaque IDs or framework IDs consistently, explicit organization scope and database constraints. Transactions local to each store; no distributed transaction fantasy.

## Entity relationships
users -> memberships -> customer_accounts -> service_locations -> subscriptions -> network_identities.
subscriptions -> products + versioned billing policy; invoices -> lines -> payment_allocations <- payments <- checkout_attempts.
subscriptions -> entitlement holds / state events -> desired policy version -> outbox -> per-target applied version / attempts.
NAS -> routing domains -> subnets/pools -> IP allocations; service -> bindings -> ONT/ACS identity and scoped OLT/PON/ONU; enclosures -> components -> ports -> fiber segments.
assets -> movements/assignment; work_orders -> service/location/technician; tickets -> messages/attachments/incident; notifications -> event/channel/delivery attempt.
Names illustrative, schema migrations enforce real unique keys and FKs. Cross-instance references are IDs, no cross-DB FK or distributed joins in hot paths.

## Critical workflows
1. Order approved and required installation payment verified -> core transaction creates order/identity intent once -> outbox -> provisioning -> technician manual setup -> observed activation -> anchor established.
2. Scheduler locks service/period -> creates immutable invoice snapshot unique per service/period/type -> notification outbox; payment checkout locks selected invoices, gateway callback validates event/reference/amount -> atomic allocation to all invoices once -> entitlement recalculation -> network job. Separate payment status, commercial entitlement and observed connection. Hold precedence: manual/security/cuti not overridden by financial payment.
3. Provisioner consumes monotonically versioned desired state. Revalidate current version and hold before each target write; serialize per service, verify readback, persist result, retry bounded backoff. Partial success stays visible, reconcile; never overwrite newer state. Local PPP record wins over RADIUS; mirror is NOT automatic fallback. Explicit controlled authority transition after lab tests. Known revoked access must not be restored by stale projection. Billing outage retains last applied policy, but new revocation cannot reach disconnected NAS. No guarantee against physical network outage.
4. Collector independently polls known targets with per-device concurrency limit, jitter, deadlines, bounded backoff; batch telemetry, bounded disk spool with dedup/replay. Persist source/observed timestamp, vendor raw reason, unit, freshness, quality. Unknown/stale != offline. Never let polling write network or business policy. Never sum overlapping RADIUS and router counters for same interval; mark gaps/reset/wrap.
5. Smart binding reads indexed observations; match with scope, freshness, corroboration; commit transaction rechecks evidence/ownership and uniqueness. Binding does not provision. OLT registration manual.
6. Notification outbox uses durable event ID + recipient + channel dedup; retries separate from core; FCM push is hint, inbox canonical. WA optional, no auth dependence.

## Adapter contract (conceptual)
Read capability discovery + normalized observations; write interface only for approved managed NAS/AAA/ACS actions. Report unsupported/unknown explicitly. GLOBAL V1600GS family candidate SNMP-first + bounded read CLI fallback; HSGQ G01ID SNMP inventory/status + validated CLI optics where SNMP differs. Verify model/firmware, index, scaling, direction and sentinels per model; no universal OID assumptions or automatic OEM equivalence. No live addresses, credentials or diagnostic dumps in public repo. Test via sanitized fixtures. OLT write capability absent in MVP.
DNS profile adapter maps stable service identity/source IP to resolver policy; test both nodes, cache separation, IPv6 and no reconnect.

## Reliability and privacy
Outbox replay, transactional uniqueness, idempotency keys and audit; encrypted recoverable network credentials only where protocol requires; password hashes for portal, encrypted TOTP secret and hashed single-use recovery codes proposed. TLS, private management network, scoped read/write credentials, RBAC, rate limits, no public device endpoints. Health checks include oldest queue age, projection lag, stale collector and backup status. Backup proposal PG PITR + verified restore + Proxmox backup and offsite copy; define RPO/RTO before production. No live secrets or customer information in public repository.
