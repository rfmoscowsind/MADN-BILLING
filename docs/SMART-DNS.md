# Smart DNS (M4.2)

Smart DNS stores a desired policy for each subscription and records resolver-reported state. This slice does not issue real resolver pushes: resolver reports are explicit API inputs for integration/testing only.

## Modes and policy mapping

| Mode | block_ads | block_security | recursion | blocklists |
|---|---:|---:|---:|---|
| `nonblocking_forwarding` | false | false | false | `[]` |
| `adblock` | true | false | false | `[ads]` |
| `security_adblock` | true | true | false | `[ads, security]` |
| `security_only` | false | true | false | `[security]` |
| `nonblocking_recursion` | false | false | true | `[]` |

Every policy includes `safe_search: false`. Smart DNS does not impose content restrictions beyond the selected ad/security blocking. Policy digest is lowercase SHA-256 of UTF-8 canonical JSON, with keys in this order: `mode`, `block_ads`, `block_security`, `safe_search`, `recursion`, `blocklists`; compact JSON, unescaped slashes and Unicode. `blocklists` order is always ads then security.

## Sync agreement and stale identity

A profile is `synced` only when every enabled resolver has reported the current version and the same expected policy digest. Missing reports prevent `synced`; no enabled resolver yields `pending` and API `reason: no_resolver`. A lagging or differing resolver report is recorded as `drift`; failed is reserved for explicit failure state as integrations evolve. Replay for the same profile/resolver/version updates the single version row and identical replay is idempotent.

The profile's `source_identity` is the current network intent's PPPoE username when present, otherwise its client IP; an observed binding is used if no intent exists. Before provisioning identity exists, a stable `subscription:<uuid>` placeholder is used. Reconcile compares the current identity with the stored one. On change it marks prior sync rows `drift` with `last_error=source identity changed`, advances the desired profile version, and records the new source identity so the stale resolver mapping is no longer claimed as current.

**No-reconnect invariant:** creating, changing, enabling or reconciling a DNS profile never changes, stops, restarts or reprovisions a PPPoE session. DNS policy writes do not create or modify subscriptions, network intents, provisioning outbox records, or any PPPoE session. They only modify DNS profile/sync records and audit history.

## Endpoints

All routes are under `/api/v1/organizations/{organization}`. GET profile by subscription requires `network.read`; DNS collection reads require `dns.read`; mutations require `dns.manage`.

- `GET|PUT /subscriptions/{subscription}/dns-profile` — read or set `mode` and `enabled`.
- `POST /subscriptions/{subscription}/dns-profile/reconcile` — recompute source identity.
- `GET /dns/profiles?sync_state=&mode=` — scoped list.
- `GET|POST /dns/resolvers` — list or add a resolver.
- `POST /dns/profiles/{profile}/resolver-syncs` — record resolver version, policy and digest.
- `GET /dns/profiles/{profile}/syncs` — inspect recorded resolver reports.

No resolver/router writes, DNS traffic forwarding, cache changes, or client DNS changes are performed in this slice.

## Portal DNS selection (2026-12-23)

The bound customer can read and change the smart DNS profile of their own subscription from the portal:

- `GET /api/v1/me/portal/{binding}/services/{subscription}/dns-profile` returns the current profile (mode, enabled, version, sync_state, last_error) or `data: null` with `meta.reason=not_configured`, plus `meta.resolvers_enabled` and the five `meta.modes`.
- `PUT` with `{mode, enabled?}` creates version 1 (201) or bumps the version (200) using exactly the same rules as the staff endpoint: prior non-drift syncs for the old version become `drift`, each enabled resolver receives a pending sync row for the new version, and `sync_state` returns to `pending`.
- Choosing a mode never reconnects PPPoE, never touches the customer's device or router, and never writes to a resolver. `meta.reason=no_resolver` tells the portal that no resolver is enabled yet, so the selection stays `pending`.
- Audit records `dns.profile.created` / `dns.profile.updated` carry `source=portal`.

