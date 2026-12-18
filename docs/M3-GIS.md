# M3.3 documented network topology

This slice implements PRD R06: a saved, organization-scoped optical topology with geographic locations, enclosure capacity, service assignments and revision history. The saved graph describes the operator's network records. Saving it does not configure an OLT, NAS, ONU, ACS device or subscriber session, and does not prove that the physical network matches the record.

The independent [optical scenario calculator](OPTICAL-SCENARIOS.md) remains a pure calculation. Importing a saved graph into that calculator starts a separate scenario and requires channel-specific powers, receiver limits and losses. Calculating or modifying that scenario does not change the saved graph.

## Model and bounds

One topology represents one declared OLT/PON tree. Multiple topologies can represent multiple PONs. `olt_ref` and `pon_ref` are operator-entered inventory references, not credentials or evidence of device discovery. Their combination is unique among active topologies in the same organization, ignoring case.

An enclosure is a geographic container (`olt`, `odc`, `odp`, `customer`, or `joint`). Components inside it are a root, a splitter, or a terminal. An enclosure can contain several components. Enclosure labels do not impose a fixed OLT–ODC–ODP splitter hierarchy: valid splitter cascades remain supported.

| Element | Contract |
| --- | --- |
| Enclosures | At most 128; optional paired latitude/longitude; no fabricated default position |
| Components | At most 256; one declared root, splitter or terminal components; enclosure reference must exist |
| Splitter outputs | 2–128 per splitter, at most 2,048 outputs in the graph; distinct port identifiers |
| PLC | Equal ideal split across its declared outputs; ratios are not accepted in the saved PLC document |
| FBT | Explicit positive output percentages summing to 100; no implied 50:50 default |
| Links | At most 512; one upstream output to one downstream input; no loop, reused output, shared input or disconnected component; depth at most 64 |
| Incomplete inventory | A root-only topology may be saved while documenting a PON; spare splitter outputs are valid |
| Geography | WGS84 latitude −90…90 and longitude −180…180; values must be finite and paired or both null |
| Fiber route | Optional two-dimensional GeoJSON `LineString` with 2–64 `[longitude, latitude]` positions per route, at most 8,192 positions overall |
| Physical length | Optional explicitly recorded length in metres, 0…10,000,000; drawing a route does not infer attenuation |
| IDs | Local graph identifiers use 1–64 ASCII letters/digits/underscore/dot/hyphen and start with a letter or digit |
| Labels | Names and labels are 1–100 characters; references allow the documented reference character set |

The root is contained in an `olt` enclosure and has one output, `out`. A splitter has its declared outputs and one input. A terminal has one input and no outputs. Other components can be placed in any permitted enclosure kind. Graph objects accept only their documented fields. Arrays are canonicalized so incidental ordering does not define a different network.

This slice supports those three component kinds and linked/free output occupancy. Explicit splice or pass-through components remain outside the saved model. Splitter outputs now support optional operator-marked reserved/faulty states; these do not represent live telemetry.

Route endpoints are not automatically snapped to enclosure coordinates. Both are operator-supplied records; neither a drawn line nor its endpoint placement establishes a surveyed cable length or physical connection.

The coordinate view renders the supplied markers and routes without external map tiles. No PostGIS extension or map-tile service is required. Geometry is stored as validated coordinates; spatial indexing, map-provider integration and automatic route surveying are outside this implementation.

## Capacity and assignments

Capacity distinguishes output ports from descendant terminals and services:

- `total_outputs` counts physical outputs declared in the document.
- `occupied_outputs` counts outputs consumed by links.
- `reserved_outputs` and `faulty_outputs` separately count operator-marked ports that cannot accept a link.
- `free_outputs` counts only usable ports (total minus occupied, reserved and faulty); legacy documents without states remain available by default.
- `descendant_terminals` counts terminals reachable below a component or enclosure's components.
- `mapped_services` counts explicit terminal-to-subscription mappings.
- `active_services` counts mapped subscriptions whose **commercial** status is `active`; it is not an online-device count.

An upstream output feeding a second splitter consumes one output even when several services exist below it. Aggregate enclosure capacity must not count the same descendant terminal or service twice when multiple components in that enclosure lie on the same path.

Assignments reference an existing subscription in the same organization. One terminal can have one subscription, and a subscription cannot occupy two current topologies. New assignments accept `pending_installation`, `active` or `cuti` subscriptions. If a previously mapped subscription becomes inactive, its exact terminal/subscription pair can remain as a documented record and is returned with `attention: inactive`; it cannot be silently moved or newly assigned. The service selector returns scoped identifiers, commercial status and product name. It does not discover a physical ONU or disclose network credentials. Binding a service to the diagram does not create or change its observed ACS/NAS binding.

## API and permissions

All paths below are under `/api/v1/organizations/{organization}` and use the existing authenticated identity/session and CSRF conventions.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/network/topologies` | Paginated active or archived topology list |
| POST | `/network/topologies` | Create a topology with a caller-generated request UUID and reason |
| GET | `/network/topologies/service-candidates` | Paginated eligible subscription selector |
| GET | `/network/topologies/{topology}` | Saved document, version, capacity and service summaries |
| PUT | `/network/topologies/{topology}` | Atomically replace the document at an expected version |
| POST | `/network/topologies/{topology}/archive` | Archive the record at an expected version |
| GET | `/network/topologies/{topology}/revisions` | Paginated immutable revision history |
| POST | `/network/topologies/{topology}/observations` | Record a manual status report or OPM measurement |
| GET | `/network/topologies/{topology}/observations` | Read a bounded page of current-revision field evidence |
| GET | `/network/topologies/{topology}/correlation` | Read incident indications and supporting/counterevidence |

Reading requires both `network.read` and `subscriptions.read`. Mutations also require `network.manage`; reading revision history also requires `audit.read`. These are the application's existing organization-wide staff permissions. No new per-POP or per-NAS delegated permission model is implied.

Mutation requests require JSON, reject extra query parameters, and are limited to 262,144 raw bytes. Unknown fields are rejected. Creation uses `{request_id, reason, document}`; replacement uses `{expected_version, reason, document}`; archival uses `{expected_version, reason}`. Reasons are required and limited to 500 characters. A stale expected version returns `409`, leaving the prior graph and assignments intact.

The first create request returns `201`. Replaying its request UUID as the same actor with the same canonical document and trimmed reason returns the current resource with `200`; changing the actor or payload under the same UUID returns `409`. A successful replacement increments the version. Replacement of an archived record returns `409`. Archiving increments the version once; repeating archival with its current version returns `200` without another revision, while repeating an old version returns `409`.

The document contains `name`, `olt_ref`, `pon_ref`, `root`, `enclosures`, `nodes`, `links` and `assignments`. It deliberately does not contain transmitter power, channel loss or device credentials. The OpenAPI contract provides complete request and response shapes.

## Transactions and history

Saved changes are serialized under database locks, validate organization references again, update the document and normalized assignment records atomically, append an immutable revision and record an audit event. Concurrent changes cannot silently overwrite a newer revision or double-book a service.

Archival requires all assignments to have been explicitly removed in a prior replacement. It preserves readable detail and revisions without silently unmapping services. It is an inventory lifecycle operation, not a network disconnect. Historical revisions remain historical: reopening a document in the UI must not silently restore or apply it to the current graph. Response timestamps use ISO 8601 with microseconds preserved. One server timestamp is shared by each topology mutation, its revision and newly changed assignments; evidence cannot predate a revision within the same second. The topology list returns summaries in pages of 50; revision history uses pages of 10.

The database rejects updates or deletions of topology revisions. The topology and observation migrations refuse to roll back while their records exist. Their PostgreSQL migration transactions lock the affected tables before checking emptiness and retain those locks through removal, preventing a concurrent insert from passing the rollback guard. Once this data is in use, recovery requires a verified backup or a forward migration that preserves the records; a destructive migration rollback is not a normal deployment step.

## Manual field evidence

Field observations are explicitly labelled `manual_field_report`. They record a technician's status report or OPM measurement against a component and the exact current topology revision. The server does not contact CHR, an OLT, an ONU or ACS to obtain these values. These endpoints require `network.read`, `subscriptions.read` and `telemetry.read`; recording additionally requires `network.manage` and the existing CSRF protection.

Recording accepts strict JSON of at most 65,536 bytes, with a request UUID, expected topology version, component ID, observation timestamp and a required note of at most 500 characters. The observation timestamp must include a timezone, cannot be in the future and cannot precede the current revision or the applicable service mapping/identity. A new event returns `201`. The same canonical request from the same actor can be replayed with `200`; changed content or actor, an archived topology, or a stale version returns `409`. A replay still checks the current topology version. Events have no update or delete API.

| Form | Required values | Interpretation |
| --- | --- | --- |
| Status | `normal`, `fault`, `los` or `unknown` | Operator report about the selected component; not a collector online/offline state |
| OPM | Input/output point, real output port when applicable, upstream/downstream direction, wavelength 400–2,000 nm, received power −100…50 dBm | Explicit measured power, separate from the optical calculator's estimated channel budget |

An input measurement applies to a splitter or terminal and has a null port. An output measurement identifies a declared splitter output or the root's `out` port. The root has no input, and terminals have no output. Direction, wavelength and measured power are never inferred. A reading on passive plant remains a manual measurement; it is not a passive device reporting telemetry.

The server privately snapshots current service mappings, subscription identity and confirmed binding lifecycle at recording time. It does not return PPP identities, ACS identifiers or the private fingerprint. If a terminal's ownership or binding identity changes, its status, measurement and note are suppressed in the current evidence response. If a nonterminal has changed descendant identities, those services are excluded from its impact attribution while the physical report remains visible. Unassigned terminals may have manual physical evidence, but that evidence cannot be retroactively attributed to a later subscriber.

The lifecycle includes the last retained released binding while a service is unbound. Binding and then releasing a device cannot revive an earlier unbound report, and a new report cannot predate that release. Subscription `updated_at` and activation identity are also part of the private context: even an unrelated subscription update conservatively requires fresh evidence. Reverification of an unchanged binding that only refreshes its observation/update timestamps does not invalidate evidence.

The current evidence reader returns at most 50 records per page, newest by observation time, recording time and event ID. Its encrypted cursor binds the organization, topology, revision, frozen response time and a private insertion high-water mark. Later records cannot enter subsequent pages even if they carry backdated observation timestamps. Changing the topology revision requires a new first page. Earlier-version events remain stored as historical evidence but are not displayed as current observations.

## Incident indications

Correlation uses only current-revision manual status reports. It selects the latest **status** per component before checking age or identity. A newer `unknown` or inapplicable report therefore suppresses an older fault. A newer OPM reading does not erase the latest status. The freshness window is 900 seconds; stale, invalid or identity-mismatched reports do not support a current fault indication.

| Indication | Supporting evidence |
| --- | --- |
| `reported_component_fault` | A fresh, applicable fault/LOS report on a nonterminal component identifies a potentially affected downstream path |
| `shared_path_indication` | Fresh terminal fault/LOS reports on at least two distinct immediate child branches within a 300-second observed-time window |
| `terminal_report` | A fresh terminal fault/LOS report that is not grouped into a broader indication |

The shared-path calculation selects the latest viable time window rather than requiring every fault in a subtree to share one window. Evidence IDs and first/last observation timestamps explain each candidate. Normal terminal reports remain visible as counterevidence.

Each candidate partitions the active, currently mapped subscriptions with unchanged identity into `reported_service_ids`, `normal_service_ids` and `unobserved_service_ids`; their union is `mapped_service_ids`. A service appears in the reported group only when applicable terminal fault evidence supports it. A component fault does not label every downstream service offline. Missing or stale evidence remains unknown. The response returns at most 64 candidates with the total count and an explicit truncation flag.

All candidates carry `conclusion: indication`. They do not automatically open tickets, configure devices, change entitlement or establish a guaranteed fault location. Any saved topology revision, including a geometry-only edit, conservatively invalidates prior-version current correlation. The separate [field-evidence contract](M3-OBSERVATIONS-CONTRACT.md) and OpenAPI specify complete shapes and failure responses.

## Acceptance boundaries

The implementation must be verified using isolated synthetic PostgreSQL data and browser flows. Required cases include cross-organization references, missing permission, stale edits, duplicate service occupancy, invalid graph/port/coordinate input, root-only drafting, custom splitter cascades, explicit archive behavior, revision/audit integrity and calculator isolation. Field evidence also requires timestamp and OPM channel validation, ownership/binding changes, newer unknown suppression, stale reports, shared-path time-window selection, normal counterevidence, immutable events, version changes and cursor isolation against later backdated inserts.

Documented topology supports incident indications through explicitly scoped, timestamped manual evidence associated with its current revision. Missing telemetry is not an offline observation; passive enclosures do not report live optical power. Automated collector ingestion and live CHR, ACS and OLT acceptance remain separate from topology persistence and manual evidence.

Production migration, actual device inventory adoption, measured geographic accuracy, sustained capacity and deployment are separate acceptance gates. Repository test results must be recorded only after the corresponding commands have run on the authorized isolated LXC.
