# M1.1a — Customer accounts and service locations

Requirements R01/R05. This slice implements an organization-scoped customer directory and multiple installation locations per account. No orders, subscription, product prices, network identity, portal-account binding, invoice generation or activation yet.

## Model and permission
- Customer account UUID, organization, name, residential/business segment, nullable contact phone/email, optimistic version and timestamps. Contacts are not globally unique, verified credentials, or proof of ownership. Mandatory phone remains a rule for portal registration; optional directory contact is a deliberate initial implementation choice to allow legacy records with missing details. Do not auto-link by contact.
- Service location UUID, organization, owning customer, label, address, version and timestamps. Multiple locations allowed. Composite FK prevents cross-organization parent association. Parent and organization are not editable by request. No delete or reassignment endpoint yet.
- `customers.read` required to list/read account and locations; `customers.manage` additionally required to create/update. Owner has both; custom roles grant these individually. Area/POP/NAS assignment scope is deferred until those resources are introduced. Organization membership and verified-phone/MFA policies still enforced.

## API
All routes under /api/v1/organizations/{organization}; cookie+CSRF session. List customers GET /customers?q=&segment=&page=, 50 records; literal case-insensitive contact/name search, normalized Indonesian phone; optional segment filter. POST /customers; GET/PATCH /customers/{customer}. Body name, segment, phone and email (null allowed); PATCH is full editable record and expected_version. GET/POST /customers/{customer}/locations; PATCH /customers/{customer}/locations/{location}, label/address and expected_version on update. Server chooses UUID and organization/parent. A stale version returns 409 without mutation. Object ID outside authorized parent/org returns 404. Audit mutation includes actor, subject and changed field names, not contact/address content.

UI uses live APIs for search/filter, pagination, creation/editing, selected customer and location list/creation/edit. Manual creation does not auto-retry a timed-out request; check the directory before retrying. Durable idempotency for imports/orders/payment is not implemented by this slice. No production exposure.

Next M1.1b: versioned product catalog, pending installation subscriptions and order workflow. Keep customer/account and portal identity separate. Formal browser E2E, larger directory search performance, broader permission scopes and operator procedures remain release gates.

## QA evidence — 2026-12-16
M0.2c commit a03f6db: 21 tests/228 assertions, Pint 33 files, Vue typecheck/build PASS. M1.1a commit 4d87d85: migration on local synthetic PostgreSQL 17.12, PHP syntax, PHPUnit 25 tests/300 assertions PASS. One single-quote style issue fixed in 858bc0b; Pint 36 files and Vue typecheck/build then PASS. No new dependencies, no GitHub Actions, no live data/network changes. Browser interaction and responsive layout not verified (no browser installed in QA LXC). Previous M0.2b separate HTTP smoke blocker remains; no production readiness assertion.

M1.1b/c now adds pending subscription per location and installation quote/approval via [catalog](CATALOG-SUBSCRIPTIONS.md) and [orders](INSTALLATION-ORDERS.md). Earlier M1.1a statements describe the historical directory-only slice. No live activation or invoices yet.
