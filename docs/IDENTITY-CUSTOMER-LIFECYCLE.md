# Scoped administration, portal binding and customer lifecycle

This additive slice implements the approved identity and customer policies for R01–R05. Implementation and isolated test evidence are separate from device, provider and production acceptance. Runtime gates remain unchanged.

## Scoped roles and delegated administration

Custom roles retain action permissions. `roles.manage` and `members.manage` explicitly delegate administration; tenant ownership is never inferred from these permissions. `roles.create/edit/delete`, `members.create/edit/delete`, `customers.create/edit`, `catalog.create/edit`, `subscriptions.create` and `orders.create/edit` grant narrower supported actions. Existing `*.manage` grants remain compatible. `customers.bind`, `subscriptions.assign`, `subscriptions.terminate`, `orders.cancel_approved` and `scopes.manage` are independent permissions.

Membership `access_scope` is either unrestricted (`all: true`) or a nonempty restriction with `area_ids`, `pop_ids`, `nas_ids`, and `assignee_ids`. The membership has one scope constraining the combined action permissions from all of its roles. Values within a dimension are alternatives; different dimensions are intersected. Areas and POPs are explicit organization records, locations carry their area/POP, and subscriptions carry their assigned user. NAS scope resolves scoped network intents or active observed bindings. Missing scope metadata denies queries, direct writes, scoped creation and delegation; it never widens a restricted grant.

Delegates can grant only permissions they possess and equal or narrower object scope. They cannot change their own membership or a role assigned to themselves, change an owner, edit a role affecting members outside their authority, or grant a broader role. Organization locks serialize role/member mutations and authorization is checked again inside the transaction. Role and membership updates return versions; delegated updates require the expected version. Existing owner calls remain backward compatible when the version is omitted.

Customer/location/subscription/order queries apply the same filters to lists and direct object reads. Supported finance and network boundaries use the shared scope helper. Restricted memberships fail closed at an endpoint until that endpoint explicitly applies object scope; an organization-wide permission alone does not override this restriction. Global catalog reading is permitted within the organization. Scoped customer creation requires an authorized initial location in the same transaction. NAS- or assignee-only membership cannot create an unassigned location.

`GET/POST /organizations/{organization}/access-scopes` lists or creates area/POP records. Lookup permits `organization.read` or `customers.read` and accepts bounded kind, name search and page filters. Creation requires unrestricted `scopes.manage`. `GET /subscriptions/{subscription}/assignment-options` supplies minimal names/IDs of permitted assignees; `PUT /subscriptions/{subscription}/assignment` requires `subscriptions.assign`, current assignment version, an in-organization assignee and a reason.

## Verified customer portal binding

Customer contact information does not identify a login account. An authorized administrator records a verification case and explicitly binds a verified portal user to a customer. A customer has one active binding; a user may have several customer accounts. A scoped administrator needs access to every location on that customer before granting portal access. Binding and release preserve their history and reject conflicting retries.

Administrative routes under an organization:

- `GET/POST /customers/{customer}/portal-bindings`
- `POST /customers/{customer}/portal-bindings/{binding}/release`

Creation takes a request UUID, registered user UUID, current customer version, non-sensitive verification reference and explicit identity/ownership verification attestation. Release requires an explicit reason and confirmation. No contact match, registration or customer-provided role can self-bind an existing service.

Authenticated self-service routes do not require a staff membership:

- `GET /me/portal` returns the caller's active customer bindings and applicable MFA requirement.
- `GET /me/portal/{binding}/services`, `/invoices`, `/payments` return bounded customer-owned lists with only customer-facing fields. A legacy manual receipt without a customer ID is visible only when it has no unallocated amount, at least one allocation to this customer's invoice, and no allocation to another or unresolved customer. A receipt explicitly assigned to this customer is also excluded if any allocation belongs elsewhere; mixed receipts never expose their full amount in the portal.
- `GET /me/portal/{binding}/services/{subscription}/usage` calls the existing read-only NOC bridge. The default raw view accepts at most 24 hours. Optional `resolution_seconds` of 60, 3600 or 86400 selects retained rollups with at most 500 buckets; only complete UTC buckets inside the permitted interval are returned. Ownership starts at the later of portal verification and the current confirmed observed network binding. Without an observed binding, an active PPPoE service can use its unreleased activation intent, starting at `activation_verified_at`. IPoE and static circuit intents do not imply PPP session ownership. After the bounded read, the session version/revocation, fresh verified-phone and MFA state, portal binding, subscription ownership, network identity and ownership boundary are checked again. Missing source data stays unavailable or unknown.

The portal's payment creation uses the existing authenticated and reconciled checkout domain, with separate customer ownership checks. No portal path verifies manual money, sets payment state or changes provisioning. Disabling a binding removes access on the next request, including an already logged-in session. Enforced organization MFA also applies to portal identities.

## All-factors-lost recovery

Recovery is an explicitly privileged global operation, independent of tenant roles. `madn:recovery-operator` grants or revokes a recovery operator from the authorized local console; granting requires a verified account with MFA and a non-sensitive case reference. The web recovery operator must reauthenticate with password and MFA and attest out-of-band identity and phone verification. Owner and privileged recovery-operator accounts require the separate offline procedure.

`POST /identity-recovery/assist` issues a 15-minute one-time code to an authorized global operator. The value is delivered privately and is never stored in audit. Issuance revokes all existing sessions and invalidates previous assistance. `POST /auth/recover-account` consumes that code once, sets a new password and verified phone, removes the lost MFA enrollment/recovery codes, and revokes all sessions again. It does not log the user in. An organization requiring MFA stays inaccessible until reenrollment.

`madn:recover-account` provides the operator-console route. Recovery of an owner requires explicit `--owner-offline` and independent offline identity/authority verification. A phone assigned to another login is refused; recovery never automatically transfers a contested number. No account, role or real credential is modified by installation of this feature.

## Approved installation cancellation

The existing preapproval cancellation remains. Postapproval cancellation before verified activation is a separate action requiring `orders.cancel_approved`; a positive approved refund also requires `payments.refund`. The request records actual installation costs, reason, expected order version and an idempotency UUID.

`POST /installation-orders/{order}/cancel-approved` preserves the customer, service, order, issued invoice and payment history. A paid invoice and allocation remain unchanged. Refund approval is a record, not a transfer. For an unpaid issued invoice, a formal credit records the waived amount while the agreed retained installation cost stays collectible. Positive unpaid cost without an invoice is refused until the invoice is issued.

`POST /installation-cancellations/{cancellation}/refunds` records an already completed manual return with amount, external proof reference and return date. The cumulative amount cannot exceed either the approved refund or the remaining invoice/payment principal after all refund/reversal streams. Repeated evidence cannot create a second refund. Gateway fees are not implicitly refunded.

Any previously projected network intent is moved to disabled desired state through a new durable version. A proven never-projected initial reservation keeps its original blocked jobs and version as evidence; it does not fabricate successful device receipts. `POST /installation-cancellations/{cancellation}/release-network` releases reservations only through the verified deprovisioning helper, with fresh authorization checked again after external readback. Unknown device state retains addresses and bindings.

## Permanent termination

`GET/POST /subscriptions/{subscription}/termination` records an authorized permanent termination. Approval requires `subscriptions.terminate`, current commercial status, current intent version, reason and confirmation. It sets commercial status `terminating`, preserves debt and customer history, and queues disabled desired access. It is separate from cuti, isolation and the 45-day retrieval follow-up.

`POST /subscriptions/{subscription}/termination/complete` additionally requires `network.provision`. Completion only follows current disabled projection, authoritative readback and absence of active network use; an externally bound identity without proof remains pending. A projected service always receives the termination approval's own disabled version, even when it was already suspended, so an older cuti receipt cannot become the termination cutoff. The immutable release event records the actual verified disabled time. Completion uses that timestamp's WIB date as the exclusive final-billing cutoff, finalizes earned unissued periods and opens reviews for issued future service before setting `terminated`. Delayed operator completion and retries preserve the original shutdown time and debt. Fresh session, permissions and subscription scope are checked again after external readback.

A truly never-projected reservation can be released without device calls. A service with prior activation or a billing account cannot complete without actual shutdown evidence. An unactivated account with no billing enrollment uses its commercial approval time without claiming a device shutdown. IP release preserves reservation history. The customer can order another service using the same account.

`POST /subscriptions/{subscription}/termination/ont-return` separately records returned/not-applicable equipment and a receipt reference. Pending retrieval does not invent an ONT return, fee, or lost-asset policy. Old debt remains collectible without reactivating a cancelled or terminated service.

## Migration and verification

Migrations 29–31 add scope metadata, recovery authority, portal bindings, cancellation/refund records and termination records. Existing memberships keep their previous unrestricted scope until explicitly narrowed. Down migrations refuse to discard recorded identity or lifecycle history. Use a verified backup or forward migration once populated.

Focused PostgreSQL tests cover delegated grant/scope limits, multiple intersected dimensions, binding ownership/release, MFA policy, lost-factor recovery/session revocation, immutable paid cancellation, partial manual refund caps, unpaid retained costs, idempotency, termination/ONT history and refusal without external network evidence. Final release evidence records the exact tested source separately; no device or provider result is inferred from these fixtures.
