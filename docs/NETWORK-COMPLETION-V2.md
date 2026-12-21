# Network and telemetry completion V2

This document describes the source implementation added after cumulative commit `aefd3899c1df8b0069f15b5012b0b6f8d82f784e`. It does not certify a NAS, CHR approval, public callback, production readiness, or a deployment. The run's evidence log records **CODE COMPLETE / QA VERIFIED / LIVE VERIFIED / DEPLOYED** separately. All synthetic tests and builds run in the isolated QA LXC.

## Schema and rollout order

1. Back up core, AAA and telemetry separately and restore each into an isolated destination. Keep the previous application artifact and private runtime configuration for rollback.
2. Apply the cumulative core migrations after the lifecycle and finance migrations on which they depend. Migration 36 preserves release history and makes IPv4/MAC/circuit reservation uniqueness apply to unreleased intents. Migration 37 records versioned retention choices. Migration 38 records managed-profile ownership and operations. Migration 39 adds fresh-session and delegated-prefix fields and permits verified local IPoE/static execution. Migration 43 adds immutable NAS inventory observations; it grants no execution capability.
3. Apply `database/aaa/managed-profiles.sql` and `database/aaa/managed-circuits.sql` to the dedicated AAA database with its migration owner. The fixed allowlist is `madn_aaa`, `madn_aaa_test`, `madn_aaa_staging`, and the owned isolated rehearsal destination `madn_v2_restore_aaa`. Each target must already contain the vendor `radcheck`, `radreply`, `radgroupcheck`, `radgroupreply`, `radusergroup`, and MADN identity tables, and must contain no core identity/customer/billing tables. A matching database name alone is insufficient. There is no arbitrary database override. Grant only SELECT, INSERT and UPDATE on the two ownership/mirror tables to the existing AAA projection role. Existing vendor RADIUS projection permissions remain separate. These migrations do not run automatically from application startup. Validate the isolated restored AAA destination before applying the same versioned migration to staging.
4. For retained telemetry v1, apply `infra/telemetry/001a_upgrade_retained_v1.sql`, then the existing v2-to-v3 migration. The retained-v1 fixture proves original rows and payload digests remain intact. Historical RADIUS samples without source timestamps remain unknown; timestamps are never inferred from collection time.
5. Apply `infra/telemetry/004_retention_rollups.sql` once to telemetry v3 with a dedicated owner. Grant SELECT on `telemetry.traffic_rollups` to the NOC reader. The collector does not receive purge permissions. Existing v3 collectors and M3.2/M3.3 readers remain compatible.
6. Deploy the application, collector and maintenance binary only after focused and integrated gates pass. Keep all network execution flags false until the independently approved device-specific lab evidence has been accepted. Network configuration and secrets remain in the private runtime store.

Down migrations refuse to discard managed profile or release history. Prefer a reviewed forward correction or a verified coordinated restore. Core rollback alone cannot undo already applied device changes or AAA writes.

## Managed PPP profiles

The operator selects a mapping and requests `create`, `adopt`, or `reconcile`. Preview reads the actual RouterOS profile and AAA group, records the immutable product's upload/download rate and configured PPP local address, and stores a canonical snapshot digest. Confirmation rechecks that snapshot and its 15-minute expiry under the organization lock. Both preview and confirmation require `network.read`, `network.manage`, `network.review`, and unrestricted organization scope.

`create` requires both projections to be absent. `adopt` requires an existing compatible profile/group, no conflicting managed owner, and no unrelated users; it preserves external profile fields. `reconcile` is an explicit reviewed correction of an already owned profile to its immutable mapped product. Ordinary unchanged-version retries verify state and fail on drift. They do not silently repair external edits.

Adoption appends the ownership marker to an existing comment; subsequent reconciliation preserves that original note. Default profiles, scripted profiles, and profiles attached to a parent queue require a separate adapter contract and are refused by this simple-rate workflow. No script content is returned by discovery.

The worker additionally requires `profile_management_verified: true`. Each operation has versioned desired state, preview, confirmation, attempts, next available time, and a readback receipt. Partial external writes remain durable and retryable. A profile operation does not change a subscription's commercial plan.

## Observed NAS inventory

`GET /network/nas/{nas}/inventory` returns the latest snapshot or `null`; `POST /network/nas/{nas}/discovery` performs a bounded read and records a new immutable snapshot. Both require `network.read`, `network.manage`, and unrestricted organization scope because PPP profiles and reference counts are shared device inventory. Discovery rechecks the current session, permissions, and scope after external I/O under the organization lock.

The snapshot contains the observed RouterOS version, board, architecture, sanitized PPP profile metadata, local profile reference counts, and explicit observed/unavailable states for RADIUS, DHCP, and IPv6. Unsupported or inaccessible menus remain unknown. Script bodies, arbitrary comments, usernames and passwords are omitted; hashes retain change evidence. Each snapshot expires after 15 minutes. Discovery never changes private execution approvals, and its evidence cannot substitute for device-specific CHR acceptance. A response is bounded to 1 MiB, reads to 10,000 rows, profiles and DHCP servers to 512, and one adapter object to a 60-second operation deadline.

## Local dedicated-circuit IPoE and static access

New `ipoe_fixed` and `static_fixed` intents require a fixed IPv4 reservation, normalized unicast MAC, trusted NAS-scoped circuit ID, matching product access type, approved installation, and local authority. Both use the existing disabled-provisioning, installation-confirmation, observed-activation, restriction and release workflow. No PPP secret is generated. AAA stores versioned non-authoritative metadata in `madn_managed_circuits`; this table is **not** a MAC-only RADIUS authentication policy.

The private per-NAS `circuit_access` configuration contains:

| Field | Required meaning |
| --- | --- |
| `verified` | Independent actual lab acceptance of this circuit adapter contract |
| `evidence` | Contract version 1, private evidence reference, exact RouterOS version, and explicit independent CHR, trusted ingress, source validation, and restricted-policy approvals |
| `circuits.<id>.dedicated_vlan_verified` | Customer attachment is isolated to the specified dedicated VLAN |
| `interface`, `parent_interface`, `vlan_id` | Exact existing VLAN and parent; VLAN must not be a bridge member |
| `network` | Approved exclusive IPv4 subnet containing the reserved usable address |
| `gateway` | Exact existing usable gateway in the canonical subnet; it must differ from the subscriber address |
| `dhcp_server` | Existing static-only DHCP server bound to that interface, for IPoE |
| `support_endpoints` | Explicit IPv4/protocol/port allowlist for restricted access; TCP/UDP ports 53, 80 or 443 only |

Before writes and online verification, the adapter reads the approved device version, VLAN, exact static gateway address, interface-list membership, first IPv4/IPv6 forwarding rules, dedicated access chains, restricted endpoint policy, and DHCP server/network contract. The interface list is `madn-access-circuits`. The first IPv4 forwarding hooks jump inbound/outbound traffic into `madn-access-in` and `madn-access-out`; each has a terminal deny rule. Active FastTrack is incompatible with this contract. IPv6 forwarding on these IPv4-only access circuits must be denied explicitly. Existing general infrastructure is inspected, not automatically rewritten.

Per-intent managed guard rules match the exact dedicated interface, assigned address and inbound source MAC. A per-intent simple queue enforces the mapped product rate. IPoE additionally has an exact static lease with source-MAC checking and versioned block-access state. Restriction routes the service through the explicitly enumerated support policy before returning to the existing infrastructure rules. Restriction is written before changing the queue/lease; enablement is written last. Same-version writes only verify exact owned state. Unrelated leases, queues, rules and profiles are never adopted implicitly.

Activation requires a current bound DHCP lease with matching server, MAC and address for IPoE, or a current reachable dynamic ARP observation on the exact interface for static service, plus the expected guard, queue rate/target, and lease configuration. This readback also gates plan delivery and rollback. These observations are evidence from the configured NAS; the application does not claim to prove physical customer attachment on its own. Independent actual circuit enforcement, isolation and device-version acceptance remain deployment gates.

Existing planning-only RADIUS IPoE intents remain preserved by migration 39. They cannot execute through this local-authority adapter. A reviewed authority/circuit migration is required; automatic conversion would misstate the original network contract. Legacy imports continue to preserve observed-only ownership and do not gain automatic provisioning.

## Fixed IPv6 DHCPv6-PD over RADIUS PPP

The operator first reserves an exclusive delegated prefix in IPAM, then explicitly applies that reservation to the intent. The NAS must have both `radius_authority_verified` and `ipv6_pd_verified` enabled, and the prefix must be inside the private `ipv6_pd_networks` allowlist. Only PPP services with RADIUS authority and a pre-registered static PPP interface are supported by this fixed-PD path. Dynamic-only interface topologies and local-authoritative SLAAC require a separate contract.

The private `ipv6_pd_contract` contains `evidence` with the same independent approvals/version fields as the circuit adapter; `services.<username>.interface` and `.prefix` bind each approved static PPP interface to exactly its reserved prefix; `policy_sha256` records the reviewed static IPv6 filter/raw/mangle/NAT/address-list policy; `profile_sha256.<name>` records both normal and restricted profiles. Digests use recursively sorted object keys while preserving list order; policy digests omit object IDs and packet/byte counters, and refuse dynamic policy rows. Profiles and the device version are read back before any projection. Review must establish per-interface prefix source validation and prevent traffic from traversing an unreviewed path. The application never creates or edits those global rules, interfaces, RA settings or routes.

For enabled service, the AAA projection writes the exact `Delegated-IPv6-Prefix` and the mapped `Mikrotik-Group`, with the normal fixed/dynamic IPv4 reply and authoritative authentication state. Conflicting active prefixes or group-level address overrides block application. Overlap checks share an AAA transaction fence. The local PPP mirror stays disabled for RADIUS authority. For an already applied intent, the worker verifies disconnection of the old PPP session and records a fresh-session barrier. Online evidence must have an uptime consistent with a session established after that barrier.

Normal and restricted profiles must be distinct: normal explicitly enables IPv6, restricted explicitly disables it. Restricted and disabled projections omit `Delegated-IPv6-Prefix`; before a restricted receipt, the old delegation and route must be absent. IPv4 retains the independently reviewed support-only restriction, while IPv6 is denied completely. Resume restores the same reserved prefix and waits for a fresh session and actual delivery. This path does not implement a separate IPv6 support allowlist.

IPv6 verification reads the actual running static PPP interface for the user, discovers its dynamic DHCPv6 server by the returned interface field, then requires the exact bound dynamic delegated prefix and an active dynamic route through that interface in the main routing table. Server/interface names are never synthesized from the username. A configuration write or RADIUS reply alone does not verify IPv6 delivery. `ipv6_observed_at` is set only after this observation. This field records an observation time, not a perpetual health claim.

The same fresh-session rule is used for PPP plan changes. Commercial product/revision remains unchanged until the desired mapping has been applied and a fresh matching session is observed; finance owns the resulting adjustment workflow.

## Release and granular scope

Termination or approved pre-activation cancellation can call `NetworkRelease::confirmAndRelease`. A never-written initial reservation can be released only if it has no credential, attempted/applied outbox work or active observed binding. Other releases require current disabled desired/applied versions, both readback receipts, fresh device-disabled observation, and the matching disabled AAA projection or circuit mirror. PPP IPv6 release also requires no remaining overlapping delegated binding.

Release is idempotent for its lifecycle reference and version. It marks the IPv4/IPv6/MAC/circuit reservations released and preserves identity, audit, financial and release history. PPP usernames remain historically unique. A disabled historical projection can cease to reserve an address only when it is linked to the verified core release receipt; it is never deleted merely to free an IP. Disconnect, cuti and suspend do not release reservations.

The release event preserves `disabled_applied_at` from the verified disabled projection, separately from the later operator verification time. A termination approval for a previously projected identity queues a new disabled version even if a prior cuti or financial hold had already disabled it. This prevents an older restriction receipt from becoming the termination cutoff. Billing finalization consumes the resulting evidence in the organization's billing timezone. A proven never-projected reservation has no shutdown timestamp; missing outbox history alone never proves that a PPP identity was unwritten. Replays retain the original event evidence and recheck the lifecycle reference, current intent version, disabled state, and original timestamp before accepting the prior release.

Visible NAS, intents, bindings, manifests, availability and NOC data respect current area/POP/NAS/assignment/subscription scope. Mutations recheck action permissions after acquiring the organization lock. Global inventory/profile/retention configuration remains restricted to unrestricted organization scope. The UI reads capabilities and scope; it does not manufacture successful device status.

## Retention, aggregation and retained traffic

| Preset | Raw | Minute buckets | Hour buckets | Day buckets |
| --- | --- | --- | --- | --- |
| hemat | 7 days | 30 days | 6 months | 1 year |
| standard | 30 days | 90 days | 12 months | 2 years |
| extended | 90 days | 180 days | 24 months | 5 years |

Selecting a preset stores a compare-and-swap version and audit reason. It does not start deletion. Finance, audit, customers and independently closed session history are outside this maintenance scope.

Month/year expiry clamps month-end and leap-day to the target calendar month's last day; it cannot normalize into a later month and expire raw coverage early. The aggregation-only scheduling example is in `infra/telemetry/maintenance-timer.example.md`. No timer or purge policy is installed automatically.

`telemetry-maintain --config <private-json> --day YYYY-MM-DD` processes one completed UTC day for one organization/NAS/source. The private file contains the stream IDs, selected preset and current policy version, a storage budget in bytes, `purge: false` by default, and a private backup file path only when purge is explicitly requested. The maintenance and restored-database DSNs come from `MADN_TELEMETRY_MAINTENANCE_DSN` and `MADN_TELEMETRY_RESTORE_DSN`. Never print these variables. Runtime file permissions must exclude group/other access. The maintenance database allowlist and verified remote TLS remain mandatory.

Maintenance uses an exclusive stream advisory fence shared with ingestion. It computes minute/hour/day aggregates directly from the original source's ordered observations and preserves first/repeat/gap/reset/unknown classifications and exact decimal byte sums. Every resolution must account for every sample. A window fingerprint includes the predecessor poll and its session samples. Capacity, coverage and a real restored database matching the source are required before deleting expired data. An archive's existence or checksum by itself is insufficient.

After purge, raw windows are immutable; late spool records for an expired window require operator review. One last poll and its samples form the predecessor for the following day. Once all intervening days are sealed, obsolete predecessors are reclaimed and only the latest needed boundary remains. Operators should process completed days in order, including empty days; unprocessed gaps deliberately retain their predecessor until they can be classified safely. Hour/day rollups are not dropped with shorter-lived raw/minute data. Retention receipts remain as evidence of the backup, policy and verification.

The retained-traffic endpoint accepts resolution 60, 3600 or 86400 seconds and at most 500 buckets. It preserves source isolation and rechecks current binding ownership. Entire buckets must fit the effective request window. A counter interval that crosses ownership or query boundaries is excluded conservatively; missing samples never become zero usage. These sampled estimates are not the billing ledger.

## Verification scope and primary references

The network fixtures cover actual PostgreSQL core/AAA projections, stateful synthetic RouterOS REST lifecycle/readback, immutable inventory discovery, managed-profile preview/adoption/reconciliation, circuit restriction and release, fixed-PD delivery/restriction, and stale or conflicting release evidence. These are the intended acceptance boundaries:

| Implemented behavior | Isolated QA evidence | Separate live acceptance |
| --- | --- | --- |
| NAS discovery | Sanitized bounded response, partial menu availability, session/scope recheck, snapshot expiry | Confirm supported menus on the approved NAS version |
| Managed PPP profiles | Fresh preview/confirm, preserved external fields and comments, exact RouterOS/AAA ownership, drift refusal | Confirm independent profile-management approval and device readback |
| Local dedicated-circuit IPoE/static | Exact topology/gateway/policy readback, owned lease/queue/rules, observed activation and restriction | Prove attachment isolation, source validation, shaping and restriction on the approved device |
| Fixed RADIUS PPP IPv6 PD | Exact prefix reservation and replies, actual interface/server/binding/route correlation, fresh sessions and withdrawal | Prove delegated delivery, prefix isolation and restricted/disabled behavior on the approved device |
| Lifecycle release | Current dual-projection receipts, fresh disabled readback, retained cutoff evidence, idempotent release and reservation reuse | Confirm real disconnection and removal of usable addressing before release |

Telemetry fixtures cover retained-v1 data migration, actual Timescale backup/restore, retention expiry, exact rollup quality and scoped reads. The bounded retention fixture aggregates 1,000 subscribers across 61 polls and checks exact retained totals. The separate sustained fixture accepts 31–181 polls and 1–5,000 synthetic sessions per poll, retains its existing ingestion and overall deadlines, and exercises bounded spool refusal/recovery and exact duplicate replay. A smaller diagnostic run does not satisfy a larger representative run; a deadline failure remains a failed gate. These normalized fixtures do not prove device capacity or production capacity.

Executed results belong to the run's QA log and the exact candidate manifest; source presence does not imply they passed. A simulated device response is not live CHR evidence. A successful isolated gate does not grant the independent adapter approvals, production cutover permission, or a deployed status.

### Canonical Go and Timescale QA (20 December 2026)

The frozen canonical collector source was tested in an isolated LXC with Go 1.26.12, PostgreSQL 17.12, TimescaleDB 2.32.3, telemetry schema v3 and an actual `session_samples` hypertable. The official Go Linux/amd64 archive matched the release metadata SHA256 `625e6b3f7170876645a980a9c5813c1bba8b3182ba2d06f002b8dcbb599b9f1f`. The fresh cluster used peer-authenticated Unix sockets, distinct owner/writer/reader roles, 256 MB shared buffers and 8 MB WAL buffers; `fsync`, `synchronous_commit` and `full_page_writes` remained enabled. No production/core database was used.

`go test -race -v -count=1 -timeout=5m ./...` passed **32 top-level tests with zero failures, zero skips and no race findings**. The package took 69.392 seconds; the runner took 70.587 seconds. This included retained-v1 migration, actual backup restore/expiry, bounded retention, source and tenant scope, raw/retained NOC reads, interval parity, history and topology. An earlier attempt against the already-used QA database failed its fresh-fixture guards and one unchanged bounded-polling timeout; that evidence was preserved. A separate fresh cluster and a coordinated quiet window resolved the fixture conditions without clearing existing data or relaxing limits. The original bounded polling test then passed in 0.17 seconds.

| Verified context | Retention fixture | Ingestion | Maintenance | Scoped retained read |
| --- | --- | --- | --- | --- |
| Fresh-cluster full race suite, the cold run | 1,000 subscribers × 61 polls; 61,000 samples; 33,000 rollups | 13.275 s | 49.953 s | 21.663 ms |
| Earlier focused race suite on a previously populated QA cluster, the warm run | Same fixture and exact totals | 15.307 s | 6.574 s | 22.953 ms |

Both retention runs preserved the 60-second SQL statement limit and the original exact-byte/interval assertions. These labels describe the observed database/run contexts, not a controlled operating-system cache experiment or a production capacity measurement. The final predecessor query uses the exact timestamp/session index lookup; the separate measured plan recorded one matching predecessor per probe and no scans of unrelated chunks. The full suite's 256-binding topology fixture, with 4,096 old and 512 recent records, completed in 130.679 ms.

`collector`, `noc-query` and `telemetry-maintain` were built from the same 33-file Go/module source manifest with `CGO_ENABLED=0` and `-trimpath`; `go version -m` and binary hashes were recorded. The race suite used `CGO_ENABLED=1`. Source fingerprints were unchanged across the builds and final gate. The private build manifest SHA256 is `563c72028a88d26fb23671281800404510e136b0bf8e9bbb4e0ed794986c3e88`; the fresh full-race log SHA256 is `abf3921917f0227be19539c9038a962a88d711c485929331c23b9f57b70f8aa9`.

The **181-poll × 5,000-session representative sustained gate PASSED** on the unchanged canonical collector candidate in isolated CT166. It persisted 905,000 samples and verified 181 committed replays, with zero missing polls/samples, zero final spool files/bytes, and ingest p95 527.520 ms. The 301-second benchmark context, 10-second drain limit, six-minute Go test timeout and full durability settings were preserved; one cycle overrun and one delayed poll were recorded. Earlier failed workloads remain retained as failed evidence. This finite synthetic result does not substitute for live NAS approval, realistic multi-day deployment capacity, production cutover approval or deployment verification.

Primary vendor references used for the adapter fields and semantics:

- [RouterOS REST API](https://manual.mikrotik.com/docs/developer-guides/rest-api/)
- [RouterOS PPP profile](https://manual.mikrotik.com/docs/cli-reference/ppp/profile/)
- [RouterOS RADIUS attributes](https://manual.mikrotik.com/docs/authentication-authorization-accounting/radius/)
- [RouterOS DHCP leases](https://manual.mikrotik.com/docs/cli-reference/ip/dhcp-server/lease/)
- [RouterOS IPv6-PD over PPP](https://manual.mikrotik.com/docs/virtual-private-networks/pppoe/ipv6-pd-over-ppp/)
- [RouterOS DHCPv6 binding](https://manual.mikrotik.com/docs/cli-reference/ipv6/dhcp-server/binding/)
- [RouterOS firewall filtering](https://manual.mikrotik.com/docs/firewall-and-quality-of-service/firewall/filter/)
