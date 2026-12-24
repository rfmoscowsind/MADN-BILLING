# API contract v1 — implementation blueprint

Proposed routes; not live endpoints. Introduce OpenAPI 3.1 contract for each implemented slice under contracts/ and validate requests/responses against it. Avoid stubs that claim success. Clients share versioned REST; breaking changes require new major version and migration policy. All paths below relative to /api/v1.

## Common behavior
JSON UTF-8, ISO 8601 timestamps with timezone, IDR integer amounts, opaque IDs. Lists paginate with bounded per_page and explicit filters; stable order. Response {data, meta?}; errors {error:{code,message,fields?,request_id}}. 401 unauthenticated, 403 denied, 404 inaccessible/not found as appropriate, 409 conflict/stale version, 422 validation, 429 throttled, 503 unavailable. Never reveal other customer existence or secrets. Browser secure session cookie + CSRF, mobile revocable scoped bearer credentials (implementation choice pending); MFA challenge for enrolled/enforced users. Authorization at every object query and action, not only route or frontend. Public endpoints rate limited. Mutation idempotency keys scoped to actor/org/action; same key+payload returns prior result, changed payload conflicts. Store request fingerprint and result durably. Asynchronous accepted work returns 202 with operation ID; read operation status, no success until verified. Use version/If-Match or expected_version for conflicting edits.

## Routes by module
GET list/detail conventions implied for resources below where authorized. POST means action/create, PATCH partial edit; no destructive generic DELETE for paid invoices, active subscriptions or attached assets.
| Area | Routes (verb/path) | Access / semantics |
|---|---|---|
| Auth | POST /auth/register, /auth/login, /auth/mfa/verify, /auth/logout; GET /me, /me/sessions; DELETE /me/sessions/:id | self; admin-assisted recovery via scoped staff action |
| Admin access | GET/POST /roles; PATCH /roles/:id; POST /users/:id/roles, /users/:id/recovery | granular permission and scope; cannot grant own superior access |
| Customer | GET/POST /customers; PATCH /customers/:id; GET/POST /customers/:id/locations; GET/POST /locations/:id/subscriptions; POST /customers/:id/portal-bindings | staff scoped; bind existing manual verified |
| Catalog | GET/POST /products; PATCH /products/:id; GET/POST /products/:id/network-mappings | public published catalog vs staff settings |
| Order | GET/POST /orders; POST /orders/:id/approve, /orders/:id/cancel; POST /work-orders/:id/complete | check installation payment and actual completion |
| Billing | GET /invoices, /invoices/:id; POST /subscriptions/:id/billing-policy, /discounts, /holds, /leave, /resume; POST /invoices/:id/adjustments | policy-scoped preview/commit, audit; no silent historical rewrite |
| Payment | POST /checkouts; GET /checkouts/:id; POST /payments/manual; POST /payments/:id/verify; POST /payments/:id/refunds; GET /payment-exceptions | selected whole invoices, exact total; verify staff only |
| Gateway | POST /webhooks/tripay | public ingress only with verified provider auth/reference/amount, rate limits; no user-session trust |
| Finance | GET /reports/billing, /reports/receipts, /reports/outstanding | date/area/method, counts and amounts; finance permission |
| Network | GET/POST /nas; GET /nas/:id/discovery; GET/POST /network-profiles; POST /network-profiles/:id/adopt; GET /subscriptions/:id/network; POST /subscriptions/:id/network/reconcile | discovery read-only; approved owned writes async; explicit preview |
| IPAM | GET/POST /ipam/subnets, /ipam/pools; GET /ipam/allocations; POST /subscriptions/:id/ip-reservation | allocator uniqueness, no direct conflicting assignment |
| Provisioning | GET /operations/:id; POST /operations/:id/retry; GET /network/mismatches | scope, current policy version revalidate; no arbitrary commands |
| Binding | GET /migration/unbound; POST /migration/imports/preview; POST /migration/imports/:id/commit; POST /bindings/candidates; POST /bindings; POST /bindings/:id/release | explicit evidence and confirmation, no network write |
| ACS/OLT | GET /acs/devices, /acs/devices/:id; GET /olts, /olts/:id/pons, /pons/:id/onus, /onus/:id/optics | scoped read-only OLT, no authorize/reboot endpoint in MVP |
| GIS | GET /topology; GET/POST /enclosures, /components, /fiber-segments; GET /enclosures/:id/ports; POST /optical/scenarios, /optical/scenarios/:id/calculate; POST /optical/measurements | validate graph, scenarios isolated |
| Telemetry | GET /subscriptions/:id/usage, /subscriptions/:id/sessions; GET /devices/:id/metrics; GET /incidents | bounded time range/resolution; status quality |
| Helpdesk | GET/POST /tickets; GET/POST /tickets/:id/messages; POST /tickets/:id/assign, /transition; POST /attachments | self/staff scope, internal notes permission |
| Assets / work orders | GET/POST /assets; GET /assets/:id; POST /assets/:id/assign, /return; GET /assets/:id/movements; GET/POST /work-orders; POST /work-orders/:id/assign, /state, /evidence; GET /work-orders/:id/events; GET/POST /work-orders/follow-ups | See organization-scoped M4.1 routes and permissions below |
| Notifications | GET /me/notifications; POST /me/notifications/:id/read; GET/PATCH /notification-settings; GET/POST /notification-templates; POST /notification-templates/:id/preview, /test-send | template safe variables; authorized test recipient |
| Portal | GET /me/services, /me/invoices, /me/usage; POST /me/services/:id/booster-orders; PATCH /me/services/:id/dns-profile; POST /me/services/:id/diagnostic-reports | self ownership and product eligibility; use same domain actions as admin |
| Hotspot | GET/POST/PATCH/DELETE /organizations/:organization/hotspot/voucher-products; GET /organizations/:organization/hotspot/vouchers; POST /organizations/:organization/hotspot/vouchers/batches, /vouchers/:voucher/revoke; GET/POST /organizations/:organization/hotspot/redemptions; POST /redemptions/:redemption/reconcile, /redemptions/:redemption/revoke; GET/PUT /organizations/:organization/hotspot/trial-policy | organization RBAC and NAS scope; transactional redemption; recorded-only access grant, no device enforcement |
| System | GET/PATCH /settings; GET /audit-events, /health/summary | staff scoped, secrets never returned; public health minimal |

## M4.1 helpdesk and notifications

Implemented organization routes are detailed in [HELPDESK-NOTIFICATIONS.md](HELPDESK-NOTIFICATIONS.md): `GET/POST /tickets`, `GET /tickets/{ticket}`, `POST /tickets/{ticket}/messages|assign|state`, `GET /tickets/{ticket}/history`; `GET /notification-templates`, `PUT /notification-templates/{event}/{channel}`, `POST /notifications/preview`, `POST /notifications`, `GET /notifications`, `POST /notifications/{notification}/read`, and `GET /notifications/{notification}/deliveries`. Access is tenant- and MembershipScope-bound; message history is append-only and internal notes are filtered. Notification templates use an allowlist and the in-app inbox is canonical; external channels are never sent by this slice.

## Representative contracts (synthetic data)
### Combined checkout
POST /checkouts, Idempotency-Key required.
```json
{"invoice_ids":["inv_demo_1","inv_demo_2"],"method":"VA"}
```
Response 201 or 202 depending on gateway creation:
```json
{"data":{"id":"chk_demo","status":"awaiting_payment","principal":300000,"fee":4000,"total":304000,"currency":"IDR","expires_at":"2027-01-20T10:00:00+07:00","payment_reference":"DEMO_ONLY"}}
```
Fee illustrative, fetched from configured provider. Never trust client amount. Check ownership and outstanding status under locks; handle overlapping attempts and callback races. Verify callback signature according to provider's actual current contract, lookup canonical transaction, ensure reference/currency/amount and status match. Unique provider event/transaction ID, atomically allocate to all selected invoices. Excess/late/conflicting money becomes exception, not invented credit. Manual refund records actual external movement only.

### Billing policy
POST /subscriptions/:id/billing-policy
```json
{"expected_version":3,"cycle":"fixed","anchor_day":20,"resume_policy":"prorata","reason":"demo policy change"}
```
Validate mode, dates, product rules; show next period preview before commit. Existing invoices unchanged. Policy version increment; no network state claim.

### Smart binding
POST /bindings/candidates -> list candidate_id, source, observed_at, evidence, conflict, quality, expiry. POST /bindings with candidate_id, subscription_id, expected_version, explicit confirmation. Recheck current ownership and evidence server-side; stale/conflict -> 409. No IP-only automatic binding; no network write.

### Async provisioning
```json
{"data":{"operation_id":"op_demo","status":"pending","desired_version":12}}
```
GET /operations/:id returns status pending/running/partial/verified/failed/superseded, per-target applied versions and sanitized error. Payment verification response never implies internet restored. No raw router commands or credentials.

### Telemetry
```json
{"data":{"device_id":"onu_demo","status":"unknown","observed_at":"2027-01-20T02:00:00Z","quality":"stale","onu_rx_dbm":null,"olt_rx_dbm":null,"source":"olt"}}
```
Null for unsupported/missing. Do not infer optical attenuation unless corresponding directional TX/RX available. UI displays observation age. Bounded ranges and aggregate resolutions.

## Internal events and adapter boundaries
Core outbox: event_id, org_id, aggregate_type/id, version, event_type, occurred_at, payload, attempts. Events invoice.issued, payment.verified, entitlement.changed, provisioning.verified, binding.confirmed, ticket.message, notification.requested. Minimal payload, no credentials. Consumers durable dedup and replay; transaction creates business state and outbox together.
Collector ingestion separate scoped service identity, batch normalized observations (source/device/service ref, time, metric, unit, quality, dedup key); no arbitrary mutation endpoint. Use independent telemetry DB/ingest boundary. AAA projection writer scoped to relevant rows, accounting append/reconcile. External adapters return typed failure/unsupported, bounded timeout, verify readback. Reverb channels authorize scope; REST resync, never authoritative event-only state.

## M0.2a implemented candidate contract
[IDENTITY.md](IDENTITY.md) defines the concrete organization-scoped identity routes; this supersedes the proposed generic role and user-role routes above for this slice. TOTP, password recovery, customer-service binding and mobile credentials are not yet implemented. Do not assume the proposed routes are live.

## M0.2b implemented security contract
See [identity security](IDENTITY-SECURITY.md) and [OpenAPI](../contracts/openapi.yaml). MFA challenge is 202 with no authenticated identity. Reset/phone assistance codes are issued locally only. Existing identity and organization routes enforce phone verification and session version. Remaining planned endpoints are not live.

## M1.1a customer directory
Concrete organization-scoped routes and payloads are in [CUSTOMERS.md](CUSTOMERS.md) and the OpenAPI contract. Generic unscoped customer routes above remain proposals, not deployed endpoints.

## M1.1b catalog and subscription
See [CATALOG-SUBSCRIPTIONS.md](CATALOG-SUBSCRIPTIONS.md) and OpenAPI for implemented versioned product and pending-service operations. No billing or network actions.

## M1.1c installation order
See [INSTALLATION-ORDERS.md](INSTALLATION-ORDERS.md) and OpenAPI. Approval only evaluates payment requirement; no provisioning or payment bypass endpoint.

## Per-service automatic isolation exception

`GET` and `PUT /organizations/{organization}/subscriptions/{subscription}/isolation-exception` read or configure an explicit exception to new automatic financial holds. Reads require `billing.read` and `subscriptions.read`; writes additionally require `billing.configure`, CSRF, a reason and the current version. An optional expiry date is inclusive in Asia/Jakarta. The decision preserves debt, existing holds and actual network state. See [billing and payments](BILLING-PAYMENTS.md) and OpenAPI for the complete request, response and expiry behavior.

## Finance filters and CSV exports

`GET /organizations/{organization}/invoices` accepts `status`, `due_from` and `due_to`. `GET /organizations/{organization}/payments` accepts `method`, `verified_from` and `verified_to`; verification dates include the whole selected Asia/Jakarta calendar day. Bounds can be supplied independently, and reversed ranges or invalid filters return `422`. Existing tenant permissions and 50-row pagination remain in effect, with filters retained in pagination links. The finance summary remains an all-time summary.

The corresponding `/invoices/export` and `/payments/export` routes return UTF-8 CSV attachments under the same permissions and filters. They reject a `page` parameter and more than 10,000 matching rows with `422`; they never silently truncate an export. IDR values remain integer amounts and textual formula prefixes are neutralized for spreadsheet use. See [billing and payments](BILLING-PAYMENTS.md) for fixed columns and download behavior.

## Initial billing anchor source

Organization billing policy accepts optional `anchor_mode: configured | activation_day`. Existing policy updates preserve the mode when omitted; new policies default to configured. An explicit customer anchor override takes precedence. The activation mode resolves the day of the first verified activation in Asia/Jakarta and stores that integer day once, preserving month-end clamping and ordinary reconnect behavior. Existing accounts are unchanged. Subscription previews return the configured mode, resolved day and source without enrolling or billing a service. See [activation anchor](ACTIVATION-ANCHOR.md) for provenance, compatibility and rollback gates.

## M3.1 authorized NOC application

See [NOC-APPLICATION.md](NOC-APPLICATION.md) and OpenAPI for the organization-scoped NAS observation, confirmed-binding usage and RADIUS history routes. They require explicit telemetry/network permissions and enforce the binding ownership interval. Generic unscoped telemetry and customer self-service routes above remain proposals. Source availability and production validation are separate from API implementation.

## M3.2 cached CPE observations

See [CPE-SNAPSHOTS.md](CPE-SNAPSHOTS.md) and OpenAPI for `GET /organizations/{organization}/noc/nas/{nas}/bindings/{binding}/cpe`. It requires `telemetry.read`, `network.read` and `subscriptions.read`, resolves an active confirmed binding, and accepts no additional query parameters. The response comes from a bounded read of the GenieACS cache with explicit field mappings and identity/freshness checks. It does not request new device data, write CPE configuration or prove that a customer is online. Full OLT/vendor monitoring remains a separate slice.

## M3.3 optical scenario calculator

See [OPTICAL-SCENARIOS.md](OPTICAL-SCENARIOS.md) and OpenAPI for `POST /organizations/{organization}/network/optical/calculate`. The organization-scoped, session/CSRF-protected route requires `network.read` and accepts a bounded JSON scenario for one direction and wavelength. It performs a pure calculation without persistence, equipment operations or live-topology changes. The documented GIS and manual-evidence routes below provide separate saved records; an optical scenario does not overwrite them.

## M4.2 Smart DNS

See [Smart DNS](SMART-DNS.md) for concrete contracts: `GET|PUT /organizations/{organization}/subscriptions/{subscription}/dns-profile`, `POST` its `/reconcile` action, `GET /dns/profiles`, `GET|POST /dns/resolvers`, `POST /dns/profiles/{profile}/resolver-syncs`, and `GET /dns/profiles/{profile}/syncs`. Reads use `dns.read` (subscription profile GET retains `network.read`); writes use `dns.manage`. Resolver reports must agree on version and digest before a profile is marked synced. No external resolver push is implemented.

## M4.2 Smart DNS

See [Smart DNS](SMART-DNS.md) for concrete contracts: `GET|PUT /organizations/{organization}/subscriptions/{subscription}/dns-profile`, `POST` its `/reconcile` action, `GET /dns/profiles`, `GET|POST /dns/resolvers`, `POST /dns/profiles/{profile}/resolver-syncs`, and `GET /dns/profiles/{profile}/syncs`. Reads use `dns.read` (subscription profile GET retains `network.read`); writes use `dns.manage`. Resolver reports must agree on version and digest before a profile is marked synced. No external resolver push is implemented.

## M3.3 documented GIS topology

See [documented network topology](M3-GIS.md) and OpenAPI for the organization-scoped `/network/topologies` collection, versioned document replacement, archival, revision history and service selector. Enclosures, components, ports, explicit fiber geometry and subscription assignments are saved as one validated topology revision. Reads require `network.read` and `subscriptions.read`; mutations add `network.manage`; history adds `audit.read`. Stale updates return `409`, and service occupancy is enforced across active topologies. These routes update the operator's network records; they do not configure devices or change service entitlement. Import into the existing optical calculator creates an independent scenario with channel-specific values entered separately.

### Manual field evidence and incident indications

`POST /network/topologies/{topology}/observations` records an immutable manual status or OPM measurement against the current revision. `GET` on that path reads current-revision evidence with an encrypted cursor bound to the organization, topology, revision, frozen time and private insertion high-water mark. `GET /network/topologies/{topology}/correlation` returns bounded incident indications with evidence IDs, normal counterevidence and explicit reported/normal/unobserved service groups. All three require `network.read`, `subscriptions.read` and `telemetry.read`; recording also requires `network.manage` and CSRF protection.

### Collected session evidence on topology

`GET /network/topologies/{topology}/telemetry-correlation?source=radius|routeros` connects current saved service assignments to the existing NOC bridge in one bounded batch. It reports attributable session samples, source-reported RADIUS Stops and unknown conditions separately, then groups coincident Stops across distinct topology branches as indications. It does not infer optical faults or write manual reports. `GET /noc/nas/{nas}/bindings/{binding}/topology` resolves the current saved mapping for a confirmed binding, or returns `data: null`. Both require `network.read`, `subscriptions.read` and `telemetry.read`, and revalidate scoped identity. See [M3-TELEMETRY-CORRELATION.md](M3-TELEMETRY-CORRELATION.md) and OpenAPI for time, identity, failure and response contracts.

Status reports are visibly manual. OPM values require an explicit point/port, direction, wavelength and dBm. Latest status is selected before freshness and identity checks; unknown or changed-identity status cannot expose an older fault as current. Current indications use a 900-second freshness window, with at least two distinct child branches in a 300-second window for shared-path evidence. Terminal ownership changes suppress values and notes; private mapping/binding fingerprints are never returned. These endpoints do not poll devices or automatically create tickets. See [M3-OBSERVATIONS-CONTRACT.md](M3-OBSERVATIONS-CONTRACT.md) and OpenAPI for payloads, replay rules and error responses.


## Optional CPE binding sources

`POST /organizations/{organization}/network/bindings/discover` accepts `device_source=olt` only with `pppoe_source=none` and a serial value; it checks one unique serial across both live devices. NAS + OLT correlation is not enabled, and OLT binding commits remain out of scope.

## M4.1 work orders and assets (R09)

Concrete organization-scoped work-order, asset, movement, evidence-metadata, cuti exception and 45-day financial-hold follow-up routes are documented in [WORK-ORDERS-ASSETS.md](WORK-ORDERS-ASSETS.md). Write paths require the granular `workorders.*` / `assets.*` permissions and scoped resources. Return requires a completed retrieval order; damage is only flagged, with no billing or termination side effect. No device provisioning or raw evidence upload is included.

## Read-only OLT inventory

`GET /api/v1/organizations/{organization}/olts` and `/olts/{olt}/ons` require an authenticated session and `network.read`. OLT ids are `hsgq` and `global`. Laravel calls a TLS-verified Basic-auth facade over HTTPS GET only, configured with `MADN_OLT_READ_JSON`. Responses contain allowlisted model, uptime, counts, status and serial fields only; capacity is `null`. No write, save, reboot or authorization route exists. CT162 has no `pysnmp`; `scripts/olt-readonly-facade.py` runs beside the restricted Windows profiles, requires client-IP allowlisting and TLS, and enforces the Reader limit (35 requests, 200 OIDs, 0.32 s spacing).

## Portal booster dan diagnostik

Portal (`/api/v1/me/portal/{binding}/services/{subscription}`): `GET booster-options`, `GET/POST booster-orders`, `GET/POST diagnostic-reports`. Admin (`/api/v1/organizations/{organization}`): `GET/POST booster-products`, `PATCH booster-products/{product}`, `GET booster-orders`, `POST subscriptions/{subscription}/boosters/reconcile`. Booster wajib dibayar dulu (invoice `kind=booster`), memperbarui kecepatan efektif berdasarkan revisi produk dasar terkini, dan kedaluwarsa kembali ke paket dasar saat itu; tidak ada penulisan perangkat. Diagnostik hanya menyimpan observasi sisi pelanggan yang dibatasi; optik CPE/ONT tidak dibaca dari portal dan tidak ada field diagnosis. Permission: `boosters.read`, `boosters.manage`. Lihat [BOOSTERS-DIAGNOSTICS.md](BOOSTERS-DIAGNOSTICS.md).

## M4.3 implemented hotspot contract

The organization-scoped voucher product, batch, voucher, redemption and trial-policy endpoints above are implemented. See [Hotspot vouchers](HOTSPOT-VOUCHERS.md) for request behavior, state transitions and accounting rules; all actual NAS/queue/RADIUS enforcement remains out of scope.

## Lampiran tiket

`POST /api/v1/organizations/{organization}/tickets/{ticket}/attachments` (multipart file, maks 5 MB, allowlist png/jpg/jpeg/webp/pdf/txt dengan verifikasi magic bytes), `GET …/tickets/{ticket}/attachments`, dan unduhan privat `GET …/ticket-attachments/{attachment}` (`Content-Disposition: attachment`, `nosniff`, `no-store`). Lampiran `internal` hanya untuk pemegang `helpdesk.internal`. Lihat [HELPDESK-NOTIFICATIONS.md](HELPDESK-NOTIFICATIONS.md).

## Portal helpdesk and DNS selection (customer portal, 2026-12-23)

All routes sit inside the authenticated portal group (`/api/v1/me/portal/{binding}`) and are authorised by the active customer portal binding (phone-verified session), not by staff permissions.

| Method | Path | Behaviour |
|---|---|---|
| GET | `/me/portal/{binding}/tickets` | List tickets owned by the bound customer account (`state` filter, pagination). Internal notes are never included. |
| POST | `/me/portal/{binding}/tickets` | Customer opens a ticket (`subject`, `priority` low/normal/high/urgent, optional `subscription_id` that must belong to the customer, optional initial `body`). SLA due timestamps follow the staff SLA table. |
| GET | `/me/portal/{binding}/tickets/{ticket}` | Ticket plus customer-visible messages (kind `customer`/`reply`; `internal_note` always filtered). Optional `after` ISO-8601 cursor returns only messages created after it, plus `server_time` for REST resync after reconnect. |
| POST | `/me/portal/{binding}/tickets/{ticket}/messages` | Customer adds a message (`kind` may only be `customer`; `internal_note` is 422). A message on a `resolved`/`closed` ticket reopens it to `open` with a state-history row and audit record. |
| GET | `/me/portal/{binding}/services/{subscription}/dns-profile` | Current smart DNS profile of the customer's own subscription (or `data: null` with `meta.reason=not_configured`), enabled resolver count and the five allowed modes. |
| PUT | `/me/portal/{binding}/services/{subscription}/dns-profile` | Customer selects `mode` (one of the five smart DNS modes) and optional `enabled` (default true). Creates version 1 (201) or bumps the version (200), marks prior syncs `drift`, queues pending syncs per enabled resolver. Never reconnects PPPoE and never writes to a resolver or device. |

### Portal notification inbox (2026-12-23)

| Method | Path | Behaviour |
|---|---|---|
| GET | `/me/portal/{binding}/notifications` | In-app notifications addressed to the bound customer account, including rows addressed only via one of that customer's subscriptions. `unread=1` filters unread; paginated 50. |
| POST | `/me/portal/{binding}/notifications/{notification}/read` | Marks the owned notification read (idempotent); audit `notification.read` carries `source=portal`. Other customers' notifications return 404. |


## Portal diagnostic optics

`POST /me/portal/{binding}/services/{subscription}/diagnostic-reports` tetap menerima hanya observasi pelanggan yang dibatasi; tidak ada field diagnosis atau optik input. Dengan OLT HTTPS yang dikonfigurasi untuk organisasi dan satu binding terobservasi aktif yang memetakan serial ONU unik, server menyimpan pembacaan optik yang tersedia dari adapter GET-only. Jika config, pemetaan, transport, atau data optik tidak tersedia, laporan tetap `201` dengan `cpe_optics: null` dan alasan `olt_not_configured`, `onu_not_mapped`, atau `olt_read_failed`. Tidak ada write/save/reboot ke OLT; nilai baca tidak merupakan diagnosis. Lihat [BOOSTERS-DIAGNOSTICS.md](BOOSTERS-DIAGNOSTICS.md).
## Android customer and technician clients

See [Android client plan](ANDROID-CLIENT.md) for the owner decisions required before implementation, the existing customer/technician routes and permissions, mobile-only API gaps, security constraints, and phased delivery. Current authentication and organization routes use Laravel web sessions and CSRF; mobile bearer/session endpoints described in the plan are proposals, not implemented routes.
