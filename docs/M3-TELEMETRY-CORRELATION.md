# M3.3 — topology and collected session evidence

This slice implements PRD R01, R05 and R06 by connecting saved PON topology assignments to the existing read-only NOC query bridge. It uses already collected PPP session samples and source-reported RADIUS Stop records. It does not contact equipment, configure a collector target, create a worker, write an incident, or infer optical LOS from accounting data. Implementation, synthetic verification, live-device acceptance and deployment remain separate states.

## Operator workflow

Open a saved topology, choose **RADIUS** or **RouterOS**, and refresh its telemetry panel. Each mapped terminal has a service evidence row, including inactive services and services without a confirmed network binding. The panel shows the saved revision, snapshot time, source quality, supporting evidence and indication candidates. Refresh is explicit; there is no background browser polling.

From a confirmed service binding in NOC, the operator can look up its current saved topology and open the mapped terminal in GIS. The server resolves this relationship; inventory text such as `olt_ref` or `pon_ref` is not a NAS identity. Navigating to GIS reloads the scoped topology. An unsaved topology draft retains its navigation guard, and evidence from the saved revision cannot select components on an edited draft.

| Signal | Meaning |
| --- | --- |
| `session_observed` | The selected source supplied an attributable, recent session sample in its latest complete fresh poll. This is evidence of a sampled session, not a promise of present connectivity. |
| `session_end_reported` | RADIUS supplied a recent, unambiguous Stop record attributable to the current binding and mapping. A Stop reason does not establish a physical fault. |
| `unknown` | The current data cannot support either signal. The response states why, including missing/stale/incomplete/invalid/conflicting evidence, inactive service or absent confirmed binding. |

RouterOS has no closed-session history in this contract. Its missing session sample remains unknown. Zero traffic, a poll's row count, an unavailable source and a missing accounting record never become offline, LOS or an incident.

## Public API

Both GET routes require an authenticated identity session and the intersection of `network.read`, `subscriptions.read` and `telemetry.read` in the organization. Existing no-store and rate-limit middleware applies. No request body is accepted.

| Path relative to `/api/v1/organizations/{organization}` | Parameters | Result |
| --- | --- | --- |
| `/network/topologies/{topology}/telemetry-correlation` | Required `source=radius\|routeros`; no other query keys | Current saved revision, one common `as_of`, service evidence, source poll quality and bounded indication candidates |
| `/noc/nas/{nas}/bindings/{binding}/topology` | No query parameters | Current active saved mapping for this confirmed binding, or `data: null` when it is not mapped |

The aggregate response is `{data: {topology_id, version, as_of, source, freshness_seconds, coincidence_seconds, services, polls, candidates, candidate_count, candidates_truncated, counts}}`. Each service row includes the terminal and subscription IDs, nullable binding/NAS IDs, signal, quality, reason, freshness, applicability, nullable evidence/receipt times, an opaque evidence ID and a nullable normalized RADIUS termination cause. Polls use the existing NOC health fields plus NAS ID.

No raw PPP username, ONT serial, subscriber HMAC, database DSN or device address is returned. Clients cannot supply these identities, an observation time or an arbitrary historical range. OpenAPI contains the complete schema and reason enumeration.

Errors use the application's existing envelope: 401 unauthenticated; 403 missing permission; 404 inaccessible object or confirmed binding; 409 archived/changed topology or changed service/binding context during the read; 422 invalid body/query; 429 rate limited; 503 disabled, failed, malformed or unavailable telemetry bridge. A failed read has no stale-success fallback. An empty/unbound topology is a valid scoped result with explicit unknown applicability, and does not require an external query.

## Identity and evidence time

The application captures the current topology revision, assignment timestamps, subscription identity and confirmed binding lifecycle in a short core transaction. Only active subscriptions with a current confirmed binding enter the telemetry request. Organization, NAS and exact username are resolved on the server.

Two separate boundaries apply:

- **Ownership start:** the binding's creation time. RADIUS supplies a source session start; a session that began before that ownership cannot be attributed to the current service. The RouterOS reader does not supply a verified session start, so its signal is limited to sampled presence after the evidence boundary below.
- **Evidence start:** the latest of ownership, subscription creation/activation/update, assignment and topology revision timestamps. The sampled event or reported Stop must occur at or after this boundary. A long-running session can supply new evidence after a topology edit if its session start still belongs to the same binding.

Subscription updates conservatively require new attributable evidence. Reverification of an unchanged binding does not reset ownership. A release/rebind, including reuse of the same username, changes the binding lifecycle. Assignment, subscription, identity, revision and authorization are checked again after the bounded telemetry read. A changed context discards the result rather than transferring evidence to a new owner. Core locks are not held while the Go process reads telemetry.

The bridge uses a read-only repeatable-read transaction and one server snapshot time. Only rows received by that time are visible to this request. Freshness follows the source's observation/sample/Stop timestamp, never replay or import time. Latest evidence is selected before quality checks: a newer invalid or conflicting record must not reveal an older convenient Stop as current. The latest poll must be complete, fresh and valid. A failed or partial poll leaves the services unknown, including when older Stop evidence exists.

RADIUS session freshness additionally requires its original accounting update time. Its old open accounting row does not become fresh because a collector read it again. Conflicting retained versions of a Stop record preserve conflict quality; ambiguity is not resolved by choosing one version. Latest-record ordering includes all retained versions for each examined record, including another subscriber's conflicting revision. A later valid sample from a different session supersedes an earlier reported Stop. A sample for the same session after its own Stop, tied evidence times, or a fresh sample for another session that cannot establish ordering leaves the service unknown. A contradictory or invalid latest sample suppresses the older conclusion.

## Indication rules

The evidence window is at most 900 seconds and the coincidence window is 300 seconds. The source poll's own tighter freshness limit still applies. The graph is the current saved tree, not an unsaved optical scenario.

A `shared_session_end_indication` needs attributable RADIUS Stop evidence from at least two services in distinct immediate child branches of a component within an inclusive 300-second window. The most recent qualifying window is used. Stops confined to one child branch do not implicate that component. A remaining individual Stop is shown as `terminal_session_end`.

Each candidate retains its evidence IDs and first/last evidence times. Active mapped services below the candidate are partitioned into `reported_service_ids`, `observed_service_ids` and `unknown_service_ids`; their union is `mapped_service_ids`. A recently observed session remains visible as counterevidence. Unknown downstream services are not counted as disconnected. Multiple source sessions cannot multiply a service's support. These candidates are explicitly indications of grouped session evidence, not confirmed root causes or automatic actions.

Manual field reports and OPM measurements continue to use their existing immutable evidence routes. They are not silently merged with collected session signals or rewritten by this read.

## Bounds and runtime compatibility

The saved graph already limits nodes/assignments to 256. One refresh sends at most 256 resolved bindings to one invocation of the existing private Go bridge, across the required NAS scopes and one explicit source. There is no per-service subprocess loop, extra HTTP service or new persistent queue.

The new private `topology` operation permits at most 128 KiB JSON input. Existing private operations retain their 8 KiB input limit. Strict field/list/identity validation precedes opening the telemetry connection. The existing 256 KiB encoded response limit, 512 KiB combined process-output limit, five-second Go context, six-second PHP process deadline, three-second SQL statement timeout and SELECT-only credentials remain in place. Candidate output is capped at 64 with total/truncation metadata. These bounds are safeguards, not capacity benchmark results.

RADIUS history selection has no lifetime row/version cutoff. The query scans retained evidence once for the requested organization/NAS scopes by `as_of`. A dictionary of the at most 256 requested NAS/subscriber identities resolves optional binding references without joining every evidence row to the whole request list. It groups all versions of each record, including unmatched other-owner revisions, and retains a record only if at least one version belongs to a requested identity. The record's maximum Stop time then participates in ranking for each matched binding. This avoids statistics-dependent joins that can repeat a history scan once per retained record in a newly populated scope. The next record head detects ties: when distinct records share the newest Stop time, that Stop cannot become a positive signal based on arbitrary key ordering. Any two distinct evidence hashes already prove conflict; an exact replay remains one immutable version. Old history and older conflicted/tied records therefore do not permanently suppress a later attributable sample.

Record membership is not filtered by ownership or freshness: an old version can acquire a recent other-owner correction that must suppress a convenient clean Stop. All membership, ranking and conflict checks retain the same receipt cutoff. Processing work grows with retained history across the requested NAS scopes, including records that will be discarded because they have no requested owner. The existing statement/process deadlines bound this work; a timeout fails the whole read with 503 rather than selecting a truncated subset. The compatibility reason `evidence_limit_exceeded` remains accepted by the public contract, but this exact reader no longer emits it. No history is deleted, summarized or rewritten. Synthetic timing of the targeted large-history fixture is a smoke check, not a sustained-capacity result.

The application and `noc-query` binary must be released together for the new operation. The feature continues to use existing disabled-by-default NOC configuration. No application dependency, database migration, collector device write or GitHub Actions workflow is introduced.

## Verification and rollback

Run tests/builds only in an authorized isolated LXC with synthetic core, telemetry and accounting databases. Acceptance covers permission intersection, cross-organization/NAS/binding isolation, strict query and process envelopes, exact identity sets, ownership/time boundaries, stale source updates, invalid/conflicting latest evidence, multi-branch coincidence, observed-session counterevidence, context changes during a read, generic failures and browser response/navigation races. Exercise the actual HTTP → Go → PostgreSQL path in addition to fixtures.

Record the tested source tree, actual test results and any toolchain limitations with the review. The previously accepted TimescaleDB milestone is not repeated by this slice; its new query is exercised against isolated PostgreSQL schema v3. Live CHR counter/session acceptance, actual CPE/OLT adapter mappings, deployment and realistic sustained query volume remain separate gates.

### Isolated acceptance recorded on 2026-12-18

These recorded results cover the original automatic-correlation slice at `aabf8cd`. The subsequent closeout results are recorded separately below.

| Check | Observed result |
| --- | --- |
| Full PHP regression | 286 tests, 6,274 assertions; no failures or skipped tests |
| Focused topology telemetry and bridge with restricted core role | 36 tests, 849 assertions, including the real Go/PostgreSQL API path |
| Full Go regression | 25 top-level tests and 46 subtests; no failed or skipped tests; the two command packages contain no test files |
| Existing topology browser regression | 11 checks passed, including manual evidence, OPM, draft protection and reserved/faulty ports |
| New telemetry browser acceptance | 11 checks passed, including real NOC-to-GIS lookup, two reported Stops plus observed counterevidence, source changes, draft preservation and 400px layout |
| TypeScript, Vite, PHP style, Go formatting/vet/build/module verification | Passed; 79 frontend modules built |
| OpenAPI and runtime routes | 92 paths, 149 schemas, 975 resolved references and exact parity for 116 operations |

The new browser's primary flow used real local HTTP, the compiled Go bridge and synthetic PostgreSQL rows. Delayed responses, HTTP 503/409/403 and a mismatched response revision were explicitly simulated to exercise UI guards. Both browser suites reported no unhandled JavaScript error or external-origin request. The private browser server was stopped after each run.

Verification found and corrected an extra empty NAS field in typed Go topology requests and an ambiguous UI freshness label. The disposable test writer's initial grants were also narrowed to the existing append-only history contract before the successful full regression; tests were not weakened. No GitHub Actions workflow was added or dispatched. This original run lacked a C compiler; the subsequent closeout below resolves that race-test prerequisite. The representative 181-poll × 5,000-session sustained-load gate later passed on the unchanged canonical collector candidate; see [the cumulative V2 QA report](QA-FULL-COMPLETION-20261220.md) for exact totals and limitations.

### Exact-history and staging closeout, 2026-12-18

The isolated LXC used a privately extracted C compiler without upgrading system packages. The final full Go race run passed **25 top-level tests and 48 subtests**, with no failures, skipped tests or detected data races. The 256-binding fixture retains 4,096 old records and 512 additional recent records, including multiple requested owners, late-received ownership, exact replays, conflicting revisions and tied Stop timestamps. One targeted batch took 167.8 ms; the final full-race run measured 806.7 ms for that batch. These are individual synthetic measurements, not supported-customer or sustained-load claims.

Earlier candidate queries exceeded the existing three-second statement timeout because new-scope row estimates caused repeated history scans. Query-plan inspection led to the single-scan implementation above. The fixture size, deadlines, ownership rules and receipt cutoff were preserved; no `ANALYZE` prerequisite, planner override or truncated evidence fallback was introduced.

The accompanying organization-change draft guard passed four focused real-browser checks. NOC and optical route limiters now have distinct keys while retaining their declared 60/30 limits and shared 120-request aggregate; targeted PHP integration passed **26 tests and 816 assertions**. TypeScript, the 79-module build and changed PHP formatting passed. Prior unchanged application coverage remains the baseline above; it was not repeated wholesale.

An existing isolated staging database was privately backed up and restored on the same server. The exact 14-to-25 migration rehearsal applied 11 pending files, preserved original data across 37 tables and retained owner/authentication/grants/application-key state. Restoring that backup again recovered the original 14-migration state. Disposable clone and temporary access were removed. See [STAGING-RELEASE.md](STAGING-RELEASE.md) for release and recovery boundaries; live device gates remain independent.

Rollback restores the previous application and bridge binary together, or disables the existing NOC query configuration. No data rollback, business-state repair or device reconfiguration is required for these read-only additions. Existing manual observations and saved topologies remain intact.
