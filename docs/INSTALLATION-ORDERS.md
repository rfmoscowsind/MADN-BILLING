# M1.1c — Installation quote, order approval and commercial gate

R01/R02/R09. One order per pending subscription; the subscription retains its exact product revision. Quote installation fee and timing are snapshotted. If overridden relative to pinned terms, reason is required. Fee is integer IDR; zero iff free. One unique organization/subscription order, serialized on subscription row. Identical create replay returns existing order; different quote returns 409. No quote edit or hard deletion. Before approval, cancel with reason and retain history; associated pending subscription cancelled atomically. After approval cancellation is deliberately blocked pending payment/provisioning cancellation and refund design.

## States
- pending_approval: quote created, no service activation.
- awaiting_installation_payment: approved before_install positive fee. No API to mark paid or bypass; future verified payment allocation must advance gate.
- ready_for_provisioning: approved free or after_install. Commercial gate only, no network reservation, identity generation, work-order completion, or access claimed.
- cancelled: preapproval cancellation; no activation.

Approve/cancel require expected_version, lock subscription then order consistently, reject stale/conflicting transitions, same original transition replay idempotent, audit atomic. Database check restricts order states and blocks subscription activation during this milestone. Future verified activation migration must explicitly replace pending-only constraints; don't weaken them to fake end-to-end success.

## API and UI
GET /api/v1/organizations/{org}/installation-orders?status=&page=; GET/POST /subscriptions/{subscription}/installation-order (null if absent, quote body); POST /installation-orders/{order}/approve (expected_version); POST /installation-orders/{order}/cancel (expected_version and reason). All under organization scope, same-origin cookie/CSRF. Read requires customers.read, subscriptions.read, orders.read. orders.manage creates/cancels; orders.approve separately approves. Owner has all. UI real order form under customer location subscription and filtered installation queue. Commercial approval and service activation intentionally separate. Roles and API independently enforce authorization. No postapproval refund, actual payment, public ordering, technician assignment/asset binding, NAS/IPAM/provisioning or real activation; these depend on M1.3/M2/R09 and are not implemented. No production change. 

## QA evidence — 2026-12-16
Commit f851832 in dedicated CT157, local synthetic PostgreSQL 17.12, PHP8.4.28, Node22.24: migration applied; PHPUnit 33 tests/465 assertions, Pint43, Vue typecheck and Vite build PASS. Tests cover pinned quote after price revision, fee override reason, before/free/after gates, ignored client-paid/status fields, duplicate create/approve/cancel, preapproval cancellation, cross-org access and permission split, direct DB cross-org FK and blocked activation. No dependency changes or GitHub Actions. Browser interaction, true concurrent DB sessions, complete OpenAPI response schema conformance, payment/provider integration, network activation and production security/load remain unverified.
