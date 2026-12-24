# M3.3 manual field evidence and correlation contract

These endpoints record operator observations. They do not poll devices, write network configuration or turn missing data into an outage. All timestamps and freshness are evaluated by the server.

Prefix: `/api/v1/organizations/{organization}/network/topologies/{topology}`.

## Permissions and current graph

All calls require `network.read`, `subscriptions.read` and `telemetry.read`. Recording additionally requires `network.manage`. Object lookup is organization-scoped. Evidence references an immutable topology version; current views use the current version only. No update/delete observation endpoints are provided; a new observation supersedes an earlier one for current status. An archived topology cannot accept observations.

## POST /observations

JSON only, no query parameters, at most 64 KiB. Required common fields: `request_id` (UUID), `expected_version` (positive integer), `component_id` (node key), `kind` (`status` or `opm`), `observed_at` (RFC3339 with timezone, not future or before this topology version), `note` (nonempty, at most 500 characters).

For `status`, additionally require `status`: `normal`, `fault`, `los`, or `unknown`; `measurement` is forbidden. These are **manual field reports**, not collector online/offline states.

For `opm`, require `measurement`, and forbid `status`. Measurement is `{point: "input"|"output", port: null|string, direction: "downstream"|"upstream", wavelength_nm: integer 400..2000, received_dbm: finite number -100..50}`. Input has null port and is valid for splitter/terminal. Output identifies a real output (`out` for root or a splitter output); terminal has no output. No optical value or unit is inferred. A passive port measurement stays a manual OPM reading.

201 for a new event, 200 for identical request replay. Reusing a request ID with different canonical contents/actor gives 409. Wrong current version/archive gives 409. Invalid target/shape/time gives 422. Parent/topology lookup outside the organization gives 404. Replays remain current-version checked.

Response `data` observation: `id`, `topology_id`, `version`, `component_id`, `kind`, `source` (always `manual_field_report`), `status` (nullable), `measurement` (nullable), `observed_at`, `recorded_at`, `note`, `freshness` (`fresh`/`stale`/`invalid`), `applicability` (`current`/`identity_changed`), `excluded_service_count`. Server captures current assignment/subscription/binding identity privately; no raw PPP identity or ACS identifiers are returned. Terminal evidence is suppressed when identity changed; nonterminal impact excludes changed identities.

## GET /observations

No request body. Query accepts only optional opaque `cursor` (1–4096 characters). Return `data: {topology_id, version, as_of, freshness_seconds: 900, items: Observation[], next_cursor: string|null}`. Up to 50 items ordered by observed time, recorded time and ID descending. Cursor is encrypted and bound to org/topology/version, frozen response time and a private insertion high-water mark. Later inserts cannot enter subsequent pages even when their observation timestamps are backdated; revision changes require reload. An empty, malformed or mismatched cursor returns 422. Old/future or mismatched identity values do not become current observations. Metadata reports stale quality explicitly.

## GET /correlation

No body or query. Return `data: {topology_id, version, as_of, source: "manual_field_report", freshness_seconds: 900, coincidence_seconds: 300, latest_statuses: StatusSummary[], candidates: Candidate[], candidate_count, candidates_truncated, counts}`.

`StatusSummary`: `component_id`, `observation_id`, `status` (nullable), `observed_at`, `recorded_at`, `freshness`, `applicability`. The latest status report is selected before filtering: a newer unknown/invalid status suppresses older status, while an OPM reading does not supersede it. Only fresh, current, explicitly faulty/LOS evidence can support an indication. OPM readings alone never create a fault or diagnosis.

`Candidate`: `id` (stable within kind/version/component), `kind` (`reported_component_fault`, `shared_path_indication`, `terminal_report`), `component_id`, `enclosure_id`, `evidence_ids`, `first_observed_at`, `last_observed_at`, `mapped_service_ids`, `reported_service_ids`, `normal_service_ids`, `unobserved_service_ids`, `conclusion` (always `indication`). Service groups use active current subscriptions and unchanged assignment/binding identity. Mapped is the union of reported/normal/unobserved; reported faults require terminal evidence. A reported component fault suggests a potentially affected downstream path; it does not prove all services offline. Shared-path indication requires at least two faulty terminals in distinct child branches within a 300-second observed-time span. Normal reports are counterevidence, not silently dropped. Single ungrouped terminal reports remain visible. Return at most 64 candidates, with total/truncation metadata.

Counts: `mapped_services`, `reported_services`, `normal_services`, `unobserved_services`, `fresh_statuses`, `stale_statuses`, `inapplicable_statuses`. No candidate is a guaranteed diagnosis; no automatic provisioning or ticket creation follows.

## Identity and timestamps

Store org/topology/version/component plus a private snapshot of current service mappings, subscription identity and confirmed binding lifecycle. Subscription cancellation, customer/location changes, binding release/replacement or identity changes invalidate service attribution. While unbound, the last retained released binding remains in that lifecycle; an unbound-to-bound-to-unbound transition cannot revive an old report. The record must not precede applicable mapping/identity creation or release.

Subscription `updated_at` and activation identity are included conservatively, so any subscription update requires fresh attributable evidence. Refreshing only an unchanged binding's `observed_at`/`updated_at` does not. Topology, revision and assignment timestamps retain microseconds and share one timestamp per mutation. An observation even one microsecond before its current revision is invalid; older binding timestamps retain their existing database precision.

Current terminal observations cannot transfer to a later owner. Geometry edits conservatively invalidate prior-version correlation. Records remain historical evidence; current endpoints do not expose older versions as current state. Component kinds remain root, splitter and terminal; field reports do not add reserved/faulty port inventory states or automated device telemetry.

## Acceptance

Test permissions and cross-org IDs, malformed/oversize bodies, unknown keys, future/pre-version/pre-binding time, request replay/collision, stale version, archive, OPM point/channel/range, released/changed identity suppression, newest unknown suppression, stale reports, shared-path evidence and counterevidence, old-revision exclusion, pagination/context tampering, no external connections and no billing/provisioning changes.
