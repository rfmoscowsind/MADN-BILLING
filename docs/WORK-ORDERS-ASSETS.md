# Work orders and assets (R09)

## Data and invariants

- `assets`: UUID identity, organization-scoped serial uniqueness, type (`ont`, `router`, `other`), condition (`new`, `good`, `damaged`, `faulty`), state (`stock`, `assigned`, `returned`, `retired`), optional current subscription, and loan flag.
- `asset_movements`: immutable UUID history of stock-in, assign, return, relocate, repair, and retire transitions. A return movement sets `flagged=true` for damaged/faulty inspections; it never creates an invoice/payment or changes subscription status.
- `work_orders`: UUID, organization and optional subscription/customer/location, kind (`survey`, `install`, `maintenance`, `relocation`, `retrieval`), state, priority, assignee, schedule, summary/result, metadata-only evidence, creator and completion timestamp.
- `work_order_events`: immutable UUID actor/event history with state endpoints and JSON details. Mutations also record organization audit events.

Work-order state transitions are `open -> assigned -> in_progress -> waiting -> completed`. Cancellation is allowed from `open`, `assigned`, `in_progress`, or `waiting`. Other transitions return 409. Completing requires a result note. Assignment requires an organization member.

Asset serials are unique within an organization, backed by a database unique constraint. Assignment only accepts stock/returned assets, and an assigned asset cannot be assigned again. Return requires an assigned asset and a completed `retrieval` work order for that same subscription; only the confirmed return clears its assignment. Condition damage/fault is recorded and flagged only—no damage fee and no automatic subscription termination.

## Cuti and isolation follow-up

A retrieval for a subscription with an open `cuti` service hold is rejected with 409 (`Terdapat cuti aktif...`). An explicit `force=true` plus a non-empty reason allows the operation; both the event and audit record retain the reason. Force cannot be used when no open cuti hold exists. Automatic 45-day follow-up listing is based on an open financial hold with `created_at <= now - 45 days`, and excludes subscriptions with an open retrieval order. Creating from that list is idempotent and returns the existing open retrieval row.

## Evidence

Evidence is metadata only: `{label, kind, sha256, note}`, where kind is `photo` or `document`. SHA-256 must be 64 hex characters. Raw uploads, binary fields, protocol URLs and host/path-shaped URLs are rejected. No file storage or external evidence retrieval is performed.

## Routes

All paths below are relative to `/api/v1/organizations/{organization}` and require authenticated organization membership, permission checks and resource scoping.

| Verb | Path | Permission |
|---|---|---|
| GET, POST | `/assets` | `assets.read`, `assets.create` or `assets.manage` |
| GET | `/assets/{asset}` | `assets.read` |
| POST | `/assets/{asset}/assign` | `assets.edit` or `assets.manage` |
| POST | `/assets/{asset}/return` | `assets.edit` or `assets.manage` |
| GET | `/assets/{asset}/movements` | `assets.read` |
| GET, POST | `/work-orders` | `workorders.read`, `workorders.create` or `workorders.manage` |
| GET | `/work-orders/{work_order}` | `workorders.read` |
| POST | `/work-orders/{work_order}/assign` | `workorders.edit` or `workorders.manage` |
| POST | `/work-orders/{work_order}/state` | `workorders.edit` or `workorders.manage` |
| POST | `/work-orders/{work_order}/evidence` | `workorders.edit` or `workorders.manage` |
| GET | `/work-orders/{work_order}/events` | `workorders.read` |
| GET | `/work-orders/follow-ups` | `workorders.read` |
| POST | `/work-orders/follow-ups/{subscription}/create` | `workorders.create` or `workorders.manage` |

Owners inherit the organization permission set. Collection responses are paginated. Cross-organization or out-of-scope objects are not disclosed.

## Explicit scope limit

This slice does not provision real devices, impose damage fees, terminate subscriptions automatically, accept binary uploads, or contact external hosts. Field actors record verified work and evidence metadata; device state and billing remain separate domains.
