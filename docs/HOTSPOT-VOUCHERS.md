# Hotspot vouchers and free trial (M4.3 / R08)

## Scope and tables

All identifiers are UUIDs and all data is organization-scoped. `voucher_products` stores code/name, optional organization NAS, mode (`accumulated` or `continuous`), rate in kbps, optional quota in MB, validity in minutes, integer IDR price and availability. `vouchers` stores an org-unique random code, product, optional batch UUID and issued/redeemed/expired/revoked state. `voucher_redemptions` stores the recorded access grant, best-effort `client_ref`, optional NAS, lifecycle state, start/last-seen timestamps and consumed seconds/bytes. `trial_policies` is one upserted row per organization with duration, quota, rate, cooldown, shared pool cap and enabled flag.

No MAC-address identity guarantee is made. `client_ref` is an application-supplied best-effort string, not proof of identity. Only state is recorded: this slice does not call a NAS, queue, RADIUS server, payment walled garden or other network device. Network enforcement remains explicitly out of scope.

## Endpoints

All routes are under `/api/v1/organizations/{organization}/hotspot` and require an authenticated organization member:

- `GET/POST /voucher-products`; `PATCH/DELETE /voucher-products/{product}`
- `GET /vouchers?state=...&product_id=...`; `POST /vouchers/batches` with `product_id`, `quantity` (1–500); `POST /vouchers/{voucher}/revoke`
- `GET /redemptions?state=...&trial=...`; `POST /redemptions` with `code` or `trial: true`, `client_ref`, optional `nas_id`
- `POST /redemptions/{redemption}/reconcile` with nonnegative bounded `delta_seconds`, `delta_bytes`; `POST /redemptions/{redemption}/revoke`
- `GET/PUT /trial-policy`

`hotspot.read` grants reads; `hotspot.manage` grants writes (owners inherit both). Limited memberships see and act only within their NAS scope. Requests for a NAS outside the org return not-found; a non-owner without NAS scope cannot access an organization-wide/null-NAS record. Every write is transactionally scoped and audited.

## State and usage

Voucher state is `issued -> redeemed -> expired` or `revoked`; an issued voucher can also be revoked. Redemption state is `active -> expired | exhausted | revoked`. A voucher code transitions once from issued, under an organization lock and voucher row lock. Repeated redemption is HTTP 409; it never creates another grant. Each successful redemption sets voucher validity from the first redemption timestamp.

For `accumulated`, each successful reconcile adds nonnegative active-session seconds to the persisted counter. Disconnect/reconnect does not reset the counter; a reconnect contributes only the new active delta. For `continuous`, consumed time is elapsed wall-clock seconds since `started_at` (monotonically clamped to the validity limit); reconnect cannot restart the clock. `last_seen_at` is updated on reconcile. Bytes accumulate by nonnegative deltas. If a product has a quota, bytes clamp at `quota_mb * 1,048,576`; an exact quota hit marks `exhausted`. Time reaching product `validity_minutes`, or voucher `expires_at`, marks `expired`. If both quota and time hit in the same reconciliation, `exhausted` wins. No-quota products retain the accumulated byte counter without a quota ceiling. Trial policy duration and quota likewise end access as `expired` / `exhausted`.

The reconcile API accepts observation deltas; it does not itself prove that traffic was active or authenticate an upstream session. The integration must only submit trusted accounting observations. Nonnegative validation and capped counters prevent backward or over-limit accounting values.

## Trial caps and cooldown

The default policy is disabled until enabled by a manager; defaults are 10 minutes, 500 MB, 10,000 kbps (10 Mbps) per client, 24-hour cooldown, and 50,000 kbps shared pool. New trial starts are refused with HTTP 409 if active recorded trials in the same organization and NAS scope plus the requested per-client rate exceed `pool_rate_kbps`. Pool accounting is conservative and based on active trial grant records whose start time is within policy duration; it is not an observed device rate.

During a client's cooldown, trial redemption is idempotent: it returns the existing grant and its current active/blocked state without resetting counters or creating a row, including when that grant is expired, exhausted or revoked. A new trial is possible only after the cooldown timestamp. When `nas_id` is omitted, the pool is organization-wide across all trial grants; when supplied, the aggregate is limited to that NAS. This makes the formerly open pool-scope choice explicit for this slice.

## Audit and external I/O

Product create/update/delete, batch generation, voucher redemption/revocation, trial starts, policy changes and usage reconciliation are audit-recorded. Batch responses and the authorized voucher list include redeemable codes; protect both responses as sensitive. The UI exposes codes only to organization members with hotspot read/manage access. Tests use `Http::fake()` and assert `Http::assertNothingSent()`. The implementation performs no external network operation and does not change NAS, queue, RADIUS or payment-walled-garden state.
