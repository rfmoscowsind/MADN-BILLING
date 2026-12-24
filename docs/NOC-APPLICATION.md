# M3.1 — Authorized NOC application

This slice connects the existing Go telemetry queries to Laravel session authorization and a Vue NOC workspace. It implements PRD R01, R05 and R06. It does not enable network provisioning, change collector targets, or establish production readiness. The lower-level query semantics are described in [NOC-QUERIES.md](NOC-QUERIES.md); the HTTP contract is in [OpenAPI](../contracts/openapi.yaml).

## Authorization and identity

All routes are organization-scoped, require a valid authenticated identity session, and use the application's no-store and rate-limit middleware. `telemetry.read` and `network.read` authorize the NAS list and source health. Binding, traffic and history reads also require `subscriptions.read`. These are organization-wide permissions; this slice does not introduce per-NAS staff grants or customer self-service authorization.

The server resolves the NAS, subscription and **active confirmed observed binding** within the same organization. A desired network identity, reserved username, IP address or known telemetry HMAC is not proof of service ownership. API inputs do not accept a username, subscriber HMAC, database connection or executable path. Lists expose service IDs and product names, without customer contacts, raw usernames, ONT serials or addresses.

The binding's `created_at` is the ownership start. Reverification changes `observed_at` but does not move this boundary. Each request revalidates the binding; released bindings are unavailable. The effective query start is the later of the requested start and ownership start. A window ending before ownership is rejected. A closed-session record is excluded if any evidence version started before ownership or belongs to another subscriber. Remaining conflicting versions retain conflict quality and null measures. This deliberately limits access to confirmed ownership, even when older telemetry is present.

## HTTP contract

Paths below are relative to `/api/v1/organizations/{organization}/noc`.

| GET path | Inputs | Result |
| --- | --- | --- |
| `/nas` | `page`, default 1 | NAS IDs and names, 50 per page |
| `/nas/{nas}/health` | Required `source=radius\|routeros` | Latest poll state, freshness, observation timestamps and reported row count |
| `/nas/{nas}/bindings` | `page`, optional `q` up to 80 characters | Eligible binding and subscription IDs, product name, ownership start and verification time |
| `/nas/{nas}/bindings/{binding}/traffic` | Required `source`, `from`, `until`; window at most 24 hours | Observed five-minute usage buckets and interval quality counts |
| `/nas/{nas}/bindings/{binding}/history` | Required `source=radius`, `from`, `until`; window at most seven days; optional `limit` 1–100, default 25, and `cursor` | Source-reported closed sessions with opaque next-page cursor |

Timestamps must be ISO 8601 instants with an explicit timezone. Ranges use inclusive `from` and exclusive `until`. A five-second client clock tolerance is accepted, but the effective end is capped at server time. The maximum requested range is checked before clamping to ownership. Traffic and history return the effective `from`, `until` and `ownership_start`. List responses use the existing `{data: {data: [...], current_page, last_page, per_page, total, ...}}` pagination envelope. Other responses use `{data: {...}}`.

A next-page cursor is encrypted and bound to the original organization, NAS, binding, ownership start, source, requested range and page limit. Reuse it with the same parameters. It never grants access; authorization is repeated. Pagination is not a frozen evidence snapshot, so late accounting corrections can change results between requests.

The API returns 401 for an absent/expired session, 403 for missing permissions, 404 for inaccessible objects, 422 for invalid ranges/cursors or unsupported history source, 429 for rate limiting, and 503 when telemetry querying is disabled or unavailable. A failed query does not return fabricated empty telemetry.

## Evidence shown in the workspace

The Vue workspace provides explicit source selection, NAS and binding pagination, manual refresh, bounded time windows, usage bars with an exact-value table, and RADIUS history pagination. It clears previous data when the context changes and ignores obsolete responses. It displays loading, empty and unavailable states separately. There is no automatic polling.

| Value | Meaning and limit |
| --- | --- |
| Complete, fresh observation | A recent complete poll was collected; not proof that a NAS or customer is online |
| Reported rows | Rows in that poll; not an online-customer count |
| Stale, partial, error or missing | Observation quality is insufficient; never converted to offline |
| Traffic bytes | Valid sampled counter deltas from one source; no aggregation across RouterOS and RADIUS |
| Five-minute bucket | Deltas assigned to the UTC bin containing their observation endpoint; not uniformly distributed traffic or a five-minute bitrate |
| Missing bucket or null bytes | No valid delta is available; not a measured zero |
| Closed session | RADIUS reported a Stop record; reason is source evidence, not a proven physical fault |
| Conflict | Source record has differing immutable evidence; ambiguous fields remain null |

Byte values are decimal strings throughout the bridge and API, preserving values above JavaScript's safe integer range. Display formatting must not convert them through floating-point numbers. Final closed-session totals must not be added to sampled traffic. RouterOS does not provide closed-history capability through this slice.

## Runtime boundary and setup

Laravel invokes a configured, trusted Go executable using an argument array and JSON stdin. The executable handles one request and exits; there is no additional HTTP listener or persistent service. The bridge derives scoped subscriber keys using the collector's existing HMAC encoding. Use the same identity key as the collector, held in private runtime configuration. Do not put credentials, connection strings containing passwords, or identity keys in requests, process arguments, public repository files or logs.

The feature is disabled by default. Runtime configuration is defined in `config/noc.php`:

| Environment variable | Default | Purpose |
| --- | --- | --- |
| `MADN_NOC_ENABLED` | `false` | Enable the read-only query bridge |
| `MADN_NOC_BINARY` | Empty | Trusted absolute path to the installed executable |
| `MADN_NOC_DSN` | Empty | Private dedicated telemetry connection using a SELECT-only role |
| `MADN_TELEMETRY_ID_KEY` | Empty | Private base64 identity key shared with the collector |

Before enabling it in an authorized environment:

1. Build the matching `collector/cmd/noc-query` source in an authorized isolated LXC, then install the binary at the configured absolute path. Keep the binary and configuration outside paths writable by web users.
2. Use a separate telemetry database with schema v3 and a dedicated SELECT-only role. The core and AAA databases must not be accepted as query targets. Remote database connections require verified TLS; Unix sockets are supported for isolated QA.
3. Grant `USAGE` on schema `telemetry` and `SELECT` on `schema_version`, `polls`, `session_samples` and `closed_session_evidence`. The QA parity oracle additionally reads `session_intervals`. `default_transaction_read_only` and statement timeouts are additional safeguards, not replacements for database grants.
4. Provide the database connection and shared collector identity key through private environment/configuration. Confirm the PHP process can execute the binary and reach only the authorized telemetry database.
5. Grant the required organization permissions, verify a synthetic confirmed binding, and run the acceptance cases below before exposing the workspace.

Subprocess stdin is limited to 8 KiB, Go JSON response to 256 KiB, combined stdout/stderr to 512 KiB, the Laravel process timeout to six seconds and the Go bridge context to five seconds. Database statements retain their three-second timeout. Invalid output, process failure, missing configuration or a database outage yields a generic unavailable response; raw stderr and database details are not returned to the browser. No request changes source equipment or business/network policy.

## Acceptance and release evidence

Run tests and builds only in the authorized isolated LXC with synthetic core and telemetry databases. Do not use production data or dispatch GitHub Actions. Record the exact commit, command and observed result with the release review. Implementation, verification and deployment are separate states.

| Acceptance case | Expected behavior |
| --- | --- |
| Anonymous, missing permission, cross-organization/NAS/binding | Denied before telemetry access |
| Reserved identity without confirmed binding, or released binding | No usage/history exposure |
| Reverified or rebound identity | Original binding start remains stable; new binding cannot read previous-owner totals |
| Session or sampled delta crossing ownership start | Earlier traffic is not exposed |
| Exact large counters | Decimal bytes survive round trips without numeric precision loss |
| Missing, stale, partial, error, gap/reset/repeat | Evidence quality preserved; no fabricated zero/offline state |
| History cursor used with another context | Rejected; cursor does not grant authorization |
| Telemetry read-only role, timeout, malformed/oversized process output | Writes fail; API reports unavailable without internal details |
| Organization/NAS/binding/source switch during a request | Old response cannot repopulate the current view |
| Existing application and collector regressions | Relevant PostgreSQL tests, static checks and Vue typecheck/build pass for the release commit |

The traffic query first selects all scoped polls inside the requested window plus the immediately preceding poll, then classifies intervals using the same rules as the immutable interval view. Subscriber filtering happens after poll sequencing so failed, partial or empty polls cannot disappear and create false continuity. A parity fixture compares both implementations across RouterOS and RADIUS, reverse insertion order, window boundaries, missing samples, repeats, resets and gaps.

Remaining production gates include live CHR REST counter/identity verification, actual Timescale hypertable regression, sustained load and multi-subscriber query plans, retention, concurrent behavior, and Go race testing where the required toolchain is available. The statement timeout is a safeguard, not proof of capacity. This slice makes no throughput or supported-customer capacity claim.

### Verified in isolated LXC, 18 December 2026

| Check | Observed result |
| --- | --- |
| Full existing PHP application plus NOC tests | 139 tests, 3,605 assertions; no skips |
| Collector after bounded-query change | 22 tests, including PostgreSQL integrations and bounded/view parity; no skips; module verification, vet and build passed |
| HTTP and process boundary after rebuilt Go binary | 15 tests, 250 assertions; includes actual authenticated HTTP → subprocess → telemetry PostgreSQL |
| PHP formatting and contract coverage | Pint passed; 102 OpenAPI operations matched application routes and 827 local references resolved |
| Vue | Typecheck and production build passed |
| Browser | Real synthetic-owner login; ten desktop/mobile acceptance checks with synthetic NOC GET responses; 400px page had no horizontal overflow, zero unhandled JavaScript errors |
| Bounded query plan | A synthetic 30-day stream contained 43,199 one-minute polls. The approximately six-hour bounded query sequenced 362 poll rows, including its predecessor. This is a query-plan check, not a capacity benchmark. |

Browser cases covered exact large byte values, unmeasured gaps, fixed-window cursor pagination, conflicts, a delayed old-source response, stale/missing/unavailable/denied states, and NAS/service pagination. Browser fixtures validate rendering and response handling; the separate real PostgreSQL integration validates server data access. Runtime credentials, browser dependencies and fixture data stayed outside the repository. These results used plain PostgreSQL; Timescale and real-device gates above remain open.

Rollback for this read-only integration is to disable NOC configuration and restore the previous application/binary version. No business or telemetry data migration is introduced by the application bridge. Do not roll back unrelated collector data or network configuration.

Later combined CPE/optical application verification is recorded in [M3-ACCEPTANCE.md](M3-ACCEPTANCE.md).
