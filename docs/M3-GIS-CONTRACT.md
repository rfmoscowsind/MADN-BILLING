# M3.3 topology contract

Implementation contract for the bounded, operator-documented PON topology. These records do not configure devices or establish observed network ownership.

## Document

```json
{
  "name": "Synthetic PON",
  "olt_ref": "olt-demo",
  "pon_ref": "1/1",
  "root": "pon",
  "enclosures": [
    {"id": "cabinet", "label": "Synthetic OLT", "kind": "olt", "latitude": null, "longitude": null}
  ],
  "nodes": [
    {"id": "pon", "label": "PON 1/1", "kind": "root", "enclosure_id": "cabinet"}
  ],
  "links": [],
  "assignments": []
}
```

Every listed field is required. Enclosure kinds are `olt`, `odc`, `odp`, `customer`, `joint`. Coordinates are both null or finite WGS84 latitude [-90,90] and longitude [-180,180]. Components have kind `root`, `splitter` or `terminal`. Exactly one root matches `root` and belongs to an `olt` enclosure; it exposes output `out`. A splitter additionally requires `splitter_type` (`plc` or `fbt`) and `outputs`: PLC entries contain `port`; FBT entries contain `port` and positive `ratio_percent` summing to 100. Either output may also declare `state` as `available`, `reserved` or `faulty`; omitted means available and an explicit available state canonicalizes away. Reserved/faulty ports cannot source a link. These states are operator inventory, not observed device telemetry. Other component kinds cannot carry splitter fields. No fixed enclosure-kind hierarchy is imposed on cascades.

Links contain `{id,from,port,to,physical_length_m,geometry}`. Length is null or a finite number from 0 to 10,000,000 metres. Geometry is null or a strict GeoJSON `LineString` with 2D `[longitude,latitude]` positions. Supplied routes are independent of enclosure markers; no endpoint snap, distance, attenuation or optical reading is inferred. Channel-specific losses remain in the independent optical calculator.

Assignments contain `{terminal,subscription_id}`. A terminal and subscription can each appear once; a subscription is unique across current topologies in its organization. New assignments require a noncancelled supported commercial state (`pending_installation`, `active`, `cuti`). An existing identical terminal/subscription pair may remain when its commercial state later becomes inactive; responses flag it for attention. Mapping is operator documentation, not device discovery, account ownership or provisioning.

Identifiers are 1–64 ASCII letters/digits/underscore/dot/hyphen, beginning alphanumeric. OLT/PON references additionally allow colon and slash, and their pair is case-insensitively unique among active topologies. Names/labels are 1–100 trimmed characters. Bounds: 128 enclosures, 256 components, 512 links (a valid tree naturally has at most 255), 2,048 total output ports, 2–128 outputs per splitter, 64 hops, 64 vertices per route and 8,192 route vertices total. Unknown keys, disconnected nodes, cycles, multiple inputs and reused output ports are invalid. A root-only tree is valid during construction. Canonical arrays are sorted by identifiers.

## HTTP

Prefix: `/api/v1/organizations/{organization}/network/topologies`. Existing authenticated session, organization membership and `network.read` + `subscriptions.read` are required. Mutations also require `network.manage`; revision history also requires `audit.read`. Bodies are strict JSON objects, at most 262,144 raw bytes. Mutations accept no query parameters. Reads accept no request body.

| Method/path | Input | Result |
| --- | --- | --- |
| GET collection | `page` optional, `state=active|archived` default active | `{data: paginator<summary>}`, 50/page |
| POST collection | `{request_id: UUID,reason,document}` | Detail, 201; same actor and exact canonical document/reason replay for request ID returns current detail, 200; changed replay 409 |
| GET `/{topology}` | No query | Detail, 200 |
| PUT `/{topology}` | `{expected_version,reason,document}` | Atomic replacement, incremented version and detail, 200 |
| POST `/{topology}/archive` | `{expected_version,reason}` | Requires no assignments; first call increments version; repeat with current version returns unchanged detail |
| GET `/{topology}/revisions` | `page` optional | `{data: paginator<revision>}`, 10/page, newest first |
| GET `/service-candidates` | `page`, `q` (up to 100 characters), `topology_id` optional | Paginator (50/page) of unmapped eligible services and that topology's current mappings |

Reasons are 1–500 trimmed characters; expected versions are positive integers. Every write locks the organization and topology, rechecks subscription scope/state and inserts audit and immutable revision rows in the same transaction. A stale version, occupied service or duplicate active OLT/PON pair is 409; inaccessible scoped IDs are 404; invalid input is 422 under `error.fields`; oversized input is 413. Archived topologies remain readable and reject edits. Removing assignments is explicit in the full replacement document; archival cannot silently unmap services.

Summary: `{id,version,state,name,olt_ref,pon_ref,created_at,updated_at}`; timestamps are ISO8601. Detail adds `document`, `capacity` and `services`.

Capacity contains `total_outputs`, `occupied_outputs`, `reserved_outputs`, `faulty_outputs`, `free_outputs`, `mapped_services`, `active_services`, plus `nodes` and `enclosures` arrays. Free outputs exclude linked, reserved and faulty ports; all categories are mutually exclusive. Reservations/faults are manually documented and never auto-populated from network telemetry. Each row contains `node` or `enclosure`, output counts, `descendant_terminals`, `mapped_services`, `active_services`. Occupancy counts actual links, not descendants. Descendant and service counts within an enclosure are deduplicated. `active_services` means commercial subscription state `active`, never live online status.

Service detail entries: `{terminal,subscription_id,status,product_name,attention}`. Attention is null for a supported commercial state and `inactive` otherwise. Candidate rows: `{id,status,product_name,topology_id,terminal}` with nullable mapping fields; no customer identities or credentials. Revision rows contain `{version,state,reason,actor_id,created_at,document}` and remain immutable.

Persistence uses `network_topologies`, `network_topology_revisions`, `network_topology_nodes` and `network_topology_assignments`. The aggregate JSONB document is canonical, with normalized current node/assignment projections and composite tenant foreign keys. Historical field evidence must reference an immutable topology revision and component key, not the replaceable current projection. The existing optical scenario endpoint remains independent; importing a graph into it must leave channel-specific values blank.
