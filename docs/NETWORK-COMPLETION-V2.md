# Network and telemetry completion V2

This document describes the source implementation added after cumulative commit `aefd3899c1df8b0069f15b5012b0b6f8d82f784e`. It does not certify a NAS, CHR approval, public callback, production readiness, or a deployment. The run's evidence log records **CODE COMPLETE / QA VERIFIED / LIVE VERIFIED / DEPLOYED** separately. All synthetic tests and builds run in the isolated QA LXC.

## Schema and rollout order

1. Back up core, AAA and telemetry separately and restore each into an isolated destination. Keep the previous application artifact and private runtime configuration for rollback.
2. Apply core migrations 36–39 after the lifecycle and finance migrations on which they depend. Migration 36 preserves release history and makes IPv4/MAC/circuit reservation uniqueness apply to unreleased intents. Migration 37 records versioned retention choices. Migration 38 records managed-profile ownership and operations. Migration 39 adds fresh-session and delegated-prefix fields and permits verified local IPoE/static execution.
3. Apply `database/aaa/managed-profiles.sql` and `database/aaa/managed-circuits.sql` to the dedicated AAA database with its migration owner. Grant only SELECT, INSERT and UPDATE on the two ownership/mirror tables to the existing AAA projection role. Existing vendor RADIUS projection permissions remain separate. These migrations do not run automatically from application startup.
4. For retained telemetry v1, apply `infra/telemetry/001a_upgrade_retained_v1.sql`, then the existing v2-to-v3 migration. The retained-v1 fixture proves original rows and payload digests remain intact. Historical RADIUS samples without source timestamps remain unknown; timestamps are never inferred from collection time.
5. Apply `infra/telemetry/004_retention_rollups.sql` once to telemetry v3 with a dedicated owner. Grant SELECT on `telemetry.traffic_rollups` to the NOC reader. The collector does not receive purge permissions. Existing v3 collectors and M3.2/M3.3 readers remain compatible.
6. Deploy the application, collector and maintenance binary only after focused and integrated gates pass. Keep all network execution flags false until the independently approved device-specific lab evidence has been accepted. Network configuration and secrets remain in the private runtime store.

Down migrations refuse to discard managed profile or release history. Prefer a reviewed forward correction or a verified coordinated restore. Core rollback alone cannot undo already applied device changes or AAA writes.

## Managed PPP profiles

The operator selects a mapping and requests `create`, `adopt`, or `reconcile`. Preview reads the actual RouterOS profile and AAA group, records the immutable product's upload/download rate and configured PPP local address, and stores a canonical snapshot digest. Confirmation rechecks that snapshot and its 15-minute expiry under the organization lock. Both preview and confirmation require `network.read`, `network.manage`, `network.review`, and unrestricted organization scope.

`create` requires both projections to be absent. `adopt` requires an existing compatible profile/group, no conflicting managed owner, and no unrelated users; it preserves external profile fields. `reconcile` is an explicit reviewed correction of an already owned profile to its immutable mapped product. Ordinary unchanged-version retries verify state and fail on drift. They do not silently repair external edits.

The worker additionally requires `profile_management_verified: true`. Each operation has versioned desired state, preview, confirmation, attempts, next available time, and a readback receipt. Partial external writes remain durable and retryable. A profile operation does not change a subscription's commercial plan.

## Local dedicated-circuit IPoE and static access

New `ipoe_fixed` and `static_fixed` intents require a fixed IPv4 reservation, normalized unicast MAC, trusted NAS-scoped circuit ID, matching product access type, approved installation, and local authority. Both use the existing disabled-provisioning, installation-confirmation, observed-activation, restriction and release workflow. No PPP secret is generated. AAA stores versioned non-authoritative metadata in `madn_managed_circuits`; this table is **not** a MAC-only RADIUS authentication policy.

The private per-NAS `circuit_access` configuration contains:

| Field | Required meaning |
| --- | --- |
| `verified` | Independent actual lab acceptance of this circuit adapter contract |
| `circuits.<id>.dedicated_vlan_verified` | Customer attachment is isolated to the specified dedicated VLAN |
| `interface`, `parent_interface`, `vlan_id` | Exact existing VLAN and parent; VLAN must not be a bridge member |
| `network` | Approved exclusive IPv4 subnet containing the reserved usable address |
| `dhcp_server` | Existing static-only DHCP server bound to that interface, for IPoE |
| `support_endpoints` | Explicit IPv4/protocol/port allowlist for restricted access; TCP/UDP ports 53, 80 or 443 only |

Before writes and online verification, the adapter reads the VLAN, interface-list membership, first IPv4/IPv6 forwarding rules, dedicated access chains, restricted endpoint policy, and DHCP server contract. The interface list is `madn-access-circuits`. The first IPv4 forwarding hooks jump inbound/outbound traffic into `madn-access-in` and `madn-access-out`; each has a terminal deny rule. Active FastTrack is incompatible with this contract. IPv6 forwarding on these IPv4-only access circuits must be denied explicitly. Existing general infrastructure is inspected, not automatically rewritten.

Per-intent managed guard rules match the exact dedicated interface, assigned address and inbound source MAC. A per-intent simple queue enforces the mapped product rate. IPoE additionally has an exact static lease with source-MAC checking and versioned block-access state. Restriction routes the service through the explicitly enumerated support policy before returning to the existing infrastructure rules. Restriction is written before changing the queue/lease; enablement is written last. Same-version writes only verify exact owned state. Unrelated leases, queues, rules and profiles are never adopted implicitly.

Activation requires a current bound DHCP lease with matching server, MAC and address for IPoE, or a current reachable dynamic ARP observation on the exact interface for static service, plus the expected guard state. These observations are evidence from the configured NAS; the application does not claim to prove physical customer attachment on its own. Independent actual circuit enforcement, isolation and device-version acceptance remain deployment gates.

Existing planning-only RADIUS IPoE intents remain preserved by migration 39. They cannot execute through this local-authority adapter. A reviewed authority/circuit migration is required; automatic conversion would misstate the original network contract. Legacy imports continue to preserve observed-only ownership and do not gain automatic provisioning.

## Fixed IPv6 DHCPv6-PD over RADIUS PPP

The operator first reserves an exclusive delegated prefix in IPAM, then explicitly applies that reservation to the intent. The NAS must have both `radius_authority_verified` and `ipv6_pd_verified` enabled, and the prefix must be inside the private `ipv6_pd_networks` allowlist. Only PPP services with RADIUS authority are supported by this fixed-PD path. Local-authoritative SLAAC is not relabeled as DHCPv6-PD.

The AAA projection writes the exact `Delegated-IPv6-Prefix` and the mapped `Mikrotik-Group`, with the normal fixed/dynamic IPv4 reply and authoritative authentication state. Conflicting active prefixes or group-level address overrides block application. The local PPP mirror stays disabled for RADIUS authority. For an already applied intent, the worker verifies disconnection of the old PPP session and records a fresh-session barrier. Online evidence must have an uptime consistent with a session established after that barrier.

IPv6 verification requires the actual running dynamic PPP interface, its matching dynamic DHCPv6 server, and the exact bound dynamic delegated prefix. A configuration write or RADIUS reply alone does not verify IPv6 delivery. `ipv6_observed_at` is set only after this observation. This field records an observation time, not a perpetual health claim.

The same fresh-session rule is used for PPP plan changes. Commercial product/revision remains unchanged until the desired mapping has been applied and a fresh matching session is observed; finance owns the resulting adjustment workflow.

## Release and granular scope

Termination or approved pre-activation cancellation can call `NetworkRelease::confirmAndRelease`. A never-written initial reservation can be released only if it has no credential, attempted/applied outbox work or active observed binding. Other releases require current disabled desired/applied versions, both readback receipts, fresh device-disabled observation, and the matching disabled AAA projection or circuit mirror. PPP IPv6 release also requires no remaining overlapping delegated binding.

Release is idempotent for its lifecycle reference and version. It marks the IPv4/IPv6/MAC/circuit reservations released and preserves identity, audit, financial and release history. PPP usernames remain historically unique. A disabled historical projection can cease to reserve an address only when it is linked to the verified core release receipt; it is never deleted merely to free an IP. Disconnect, cuti and suspend do not release reservations.

Visible NAS, intents, bindings, manifests, availability and NOC data respect current area/POP/NAS/assignment/subscription scope. Mutations recheck action permissions after acquiring the organization lock. Global inventory/profile/retention configuration remains restricted to unrestricted organization scope. The UI reads capabilities and scope; it does not manufacture successful device status.

## Retention, aggregation and retained traffic

| Preset | Raw | Minute buckets | Hour buckets | Day buckets |
| --- | --- | --- | --- | --- |
| hemat | 7 days | 30 days | 6 months | 1 year |
| standard | 30 days | 90 days | 12 months | 2 years |
| extended | 90 days | 180 days | 24 months | 5 years |

Selecting a preset stores a compare-and-swap version and audit reason. It does not start deletion. Finance, audit, customers and independently closed session history are outside this maintenance scope.

`telemetry-maintain --config <private-json> --day YYYY-MM-DD` processes one completed UTC day for one organization/NAS/source. The private file contains the stream IDs, selected preset and current policy version, a storage budget in bytes, `purge: false` by default, and a private backup file path only when purge is explicitly requested. The maintenance and restored-database DSNs come from `MADN_TELEMETRY_MAINTENANCE_DSN` and `MADN_TELEMETRY_RESTORE_DSN`. Never print these variables. Runtime file permissions must exclude group/other access. The maintenance database allowlist and verified remote TLS remain mandatory.

Maintenance uses an exclusive stream advisory fence shared with ingestion. It computes minute/hour/day aggregates directly from the original source's ordered observations and preserves first/repeat/gap/reset/unknown classifications and exact decimal byte sums. Every resolution must account for every sample. A window fingerprint includes the predecessor poll and its session samples. Capacity, coverage and a real restored database matching the source are required before deleting expired data. An archive's existence or checksum by itself is insufficient.

After purge, raw windows are immutable; late spool records for an expired window require operator review. One last poll and its samples form the predecessor for the following day. Once all intervening days are sealed, obsolete predecessors are reclaimed and only the latest needed boundary remains. Operators should process completed days in order, including empty days; unprocessed gaps deliberately retain their predecessor until they can be classified safely. Hour/day rollups are not dropped with shorter-lived raw/minute data. Retention receipts remain as evidence of the backup, policy and verification.

The retained-traffic endpoint accepts resolution 60, 3600 or 86400 seconds and at most 500 buckets. It preserves source isolation and rechecks current binding ownership. Entire buckets must fit the effective request window. A counter interval that crosses ownership or query boundaries is excluded conservatively; missing samples never become zero usage. These sampled estimates are not the billing ledger.

## Verification scope and primary references

Focused tests include actual PostgreSQL core/AAA projections, stateful synthetic RouterOS REST lifecycle/readback, retained-v1 data migration, actual Timescale backup/restore, retention expiry, exact rollup quality, scoped reads, and a bounded 1,000-subscriber/61-poll load fixture. Their executed results are recorded in the run's QA log; source presence does not imply they passed. A simulated device response is not live CHR evidence.

Primary vendor references used for the adapter fields and semantics:

- [RouterOS REST API](https://manual.mikrotik.com/docs/developer-guides/rest-api/)
- [RouterOS PPP profile](https://manual.mikrotik.com/docs/cli-reference/ppp/profile/)
- [RouterOS RADIUS attributes](https://manual.mikrotik.com/docs/authentication-authorization-accounting/radius/)
- [RouterOS DHCP leases](https://manual.mikrotik.com/docs/cli-reference/ip/dhcp-server/lease/)
- [RouterOS IPv6-PD over PPP](https://manual.mikrotik.com/docs/virtual-private-networks/pppoe/ipv6-pd-over-ppp/)
- [RouterOS DHCPv6 binding](https://manual.mikrotik.com/docs/cli-reference/ipv6/dhcp-server/binding/)
- [RouterOS firewall filtering](https://manual.mikrotik.com/docs/firewall-and-quality-of-service/firewall/filter/)
