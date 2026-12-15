# M0.2a — Identity and organization access

Implemented and locally verified scope: web-session authentication (not Android tokens), registration with mandatory canonical E.164 phone (08 and 62 normalized to +62), optional unverified email, password 12 characters minimum and 72 bytes maximum, Laravel password hashing, CSRF, session rotation/logout, rate limits, self-scoped session inventory/revocation with database session driver, first owner bootstrap on authorized local CLI, organization membership, custom multi-role grants, organization-specific audit. Public registrations are always unbound, never staff or existing-customer access. Email is not a login identifier until verification is implemented.

## Bootstrap
After migrations, run `php artisan madn:bootstrap-owner` from an authorized local console. Enter organization name/slug, owner name, phone and password interactively. Password never passed via command argument. Creates the first owner only, fails if any owner already exists, no default credentials or public owner creation. Do not run against production without deployment approval.

## API (same-origin cookie + CSRF)
GET / supplies CSRF meta token; send X-CSRF-TOKEN on mutating requests, use updated meta.csrf_token after register/login/logout. Credentials and identity responses are no-store. Route contract is organization-scoped:
- POST /api/v1/auth/register: name, phone, optional email, password, password_confirmation.
- POST /api/v1/auth/login: phone, password.
- GET /api/v1/me: self identity and current memberships/permissions.
- POST /api/v1/auth/logout; GET /api/v1/me/sessions; DELETE /api/v1/me/sessions/{session} (other own active session only, database driver; id is a SHA-256 reference, never the raw session token; at most 100 most recent active sessions).
- GET /api/v1/organizations/{id}: organization.read.
- GET /api/v1/organizations/{id}/roles: roles.read; POST same path, PATCH/DELETE /roles/{role}: owner only. POST/PATCH require name and permissions array. Permissions limited to organization.read, roles.read, members.read, audit.read (only implemented capabilities).
- GET /api/v1/organizations/{id}/members: members.read; each row includes assigned role IDs and names; POST same path (user_id UUID supplied by user after authorized verification, role_ids array), PUT /members/{membership}/roles (role_ids), DELETE /members/{membership}: owner only. Adds organization membership, **not** a customer-service binding.
- GET /api/v1/organizations/{id}/audit-events: audit.read. Lists paginated with 50 rows, standard pagination object in data; details contain role IDs/permissions only, no passwords or tokens.

Every request re-reads permissions from organization-scoped DB records. Unknown/nonmember organization returns 404; missing permission 403; owner membership cannot be changed or deleted over HTTP. Multi-role permissions union. Composite foreign keys prevent cross-organization role assignment even if a caller bypasses the controller. Roles and membership writes plus audit are atomic; revocation applies to subsequent authorization checks. Owner-only mutation is intentionally not delegable yet; no client-defined permissions.

## M0.2a limits (historical)
MFA, recovery and verified phone were initially pending; see [M0.2b security](IDENTITY-SECURITY.md) for current implementation and remaining gates. Role administration has a dedicated Vue section; additional resource scopes, customer binding, Android credentials and production browser E2E are pending. All testing is in isolated LXC; no GitHub Actions.

## QA evidence (2026-12-15)
Source a5ffa12b15701018fc29bf0d22803e19990df076 in dedicated Debian 13 LXC with real local PostgreSQL 17.12, PHP 8.4.28 and Node 22.24.0. Migration applied. PHP lint, PHPUnit 11 tests/106 assertions (foundation + identity), Pint 24 files, Vue typecheck and build passed; clean checkout. Real loopback HTTP with database sessions and encrypted session payload: missing CSRF rejected 419; registration 201, self 200 (unbound, no password), second independent login 200, two sessions listed using opaque references, revoke other session 200 and its later request denied 401, logout 200 and old session denied 401. Synthetic HTTP account and listener cleaned up. No new dependencies or GitHub Actions. OpenAPI now describes only implemented candidate endpoints; formal schema-conformance test and actual browser E2E pending.

Do not expose public registration before contact ownership verification and operator recovery are finalized: without verification a phone could be preclaimed, even though registration grants no customer or staff access. MFA, recovery and additional resource scopes remain release gates.

## M0.2c — Administration UI
Role, member and audit panels use real scoped APIs, paginated 50 records. Owner can create/edit/delete roles and add, change or remove verified non-owner memberships. Role assignment choices are retained across role picker pages. Role deletion releases its assignments; owner memberships remain protected. No global user search or automatic customer binding. Read-only staff see permitted tabs; mutating controls owner-only, API still enforces access independently. No new routes or dependency. Audit list includes real event detail and WIB presentation. Additional resource scopes are introduced only when their resources exist. Browser E2E and concurrent edit conflict handling are still pending; do not claim production readiness.
