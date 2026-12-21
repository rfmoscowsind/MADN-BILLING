# Local development — M0.1 historical baseline

> This file preserves the original local-development instructions. The current cumulative project state is the M0–M3.1 V2 candidate, QA-verified and deployed to private staging. See [current completeness status](COMPLETENESS-STATUS-20261221.md) and [cumulative QA](QA-FULL-COMPLETION-20261220.md); do not interpret the historical M0.1 status notes below as the current project state.

Run builds and tests inside an authorized isolated LXC. The older slice notes below preserve their original scope; current cumulative results and remaining gates are in [QA-FULL-COMPLETION-20261220.md](QA-FULL-COMPLETION-20261220.md).

Prerequisites: PHP 8.4 with PDO PostgreSQL and Laravel extensions, Composer 2, Node 22.12+ (Node 22 current patch), npm, isolated PostgreSQL 17. Do not connect to production or legacy data. Laravel 13 is the selected framework; see https://laravel.com/docs/13.x/releases. Vue 3, Vite 8, TypeScript. The upstream Laravel skeleton files come from laravel/laravel revision 9a374465724e2e6d2d6c93ed4a607748dedafc89; see THIRD_PARTY_NOTICES.md.

Create two empty databases and dedicated roles using your local PostgreSQL administration tool: madn_dev and madn_test. Give each role access only to its own database. Configure local credentials in .env (gitignored), not source. For local tests supply DB_USERNAME and DB_PASSWORD for the test role via shell environment. Do not run test or migration commands against production.

```sh
cp .env.example .env
# Set local DB credentials in .env
composer install
php artisan key:generate
php artisan migrate
npm ci
npm run typecheck
npm run build
php artisan serve --host=127.0.0.1
```

Open http://127.0.0.1:8000. For HMR run npm run dev in another terminal. GET /up is framework liveness; GET /api/v1/health checks ability to query the core schema (not overall ISP readiness).

## Tests
Set the dedicated test role credentials, then run:
```sh
# DB_USERNAME and DB_PASSWORD must identify the isolated test role.
# Use the same test role for both commands.
DB_DATABASE=madn_test php artisan migrate --env=testing --force
composer test
npm run typecheck
npm run build
```
The test configuration forces the database name madn_test, pgsql and disables DB_URL; the integration test checks the target before inserting and rolls back its transaction. No refresh/reset of a live database. Never load production environment variables for tests.

## Status and limitations
M0.1 foundation verified in a dedicated unprivileged Debian 13 Proxmox LXC using PHP 8.4.28, Composer 2.8.8, PostgreSQL 17.12, Node 22.24.0 and npm 10.9.9. Use an isolated Proxmox LXC for tests, not GitHub Actions. Commit and use the generated dependency lockfiles; use composer install and npm ci rather than updating dependencies implicitly. M0.2a introduces identity and organization-scoped authorization; see [IDENTITY.md](IDENTITY.md). Customer data, payment, Redis/Horizon/Octane runtime, network adapter and deployment are still pending. The public page only reflects actual readiness and does not display fabricated operational statistics. Public health is minimal, rate limited and not an authenticated monitoring API. Production requires a dedicated web worker/proxy setup and health timeout policy. Laravel's development server is local only.

## LXC QA evidence — 2026-12-15
Source f39d887f835cd7f6b25acf97c0adfe1b5a56e0df plus the generated composer.lock and package-lock.json: real PostgreSQL migration, PHP syntax checks, PHPUnit 3 tests / 11 assertions, Pint (14 files), Vue typecheck, Vite build, loopback HTTP GET /up and /api/v1/health, built asset links, Composer and npm dependency advisory checks all passed. The test database was synthetic and local to the test container, using a dedicated non-superuser role. No production data or public web exposure. Composer validate reported only missing license metadata; license choice remains with the repository owner. Browser E2E, load testing and production deployment are not covered by this gate.

For identity testing use the isolated database and run migrations first. Use the database session driver (local dev and future HTTPS production); production cookie security must be enabled explicitly. Do not create demo owners in real data. See [identity bootstrap and scope](IDENTITY.md).

M0.2a QA results and known limits: [IDENTITY.md](IDENTITY.md#qa-evidence-2026-12-15). Use the checked-in lockfiles; no dependency changes in this slice.

M0.2b: [identity security and operator assistance](IDENTITY-SECURITY.md). Registration is disabled by default; synthetic tests enable it explicitly. No production registration before manual verification and contested-number support procedures are approved.

M1.1a: [customer accounts and service locations](CUSTOMERS.md). Apply the new migrations only to authorized local QA databases. Do not enable billing or network provisioning based on directory creation.

M1.1b/c: [versioned catalog and subscriptions](CATALOG-SUBSCRIPTIONS.md), [installation quote and commercial gate](INSTALLATION-ORDERS.md). Run new migrations only in authorized QA; no actual payment, activation or provisioning endpoints. Product revision and order state tests use synthetic local PostgreSQL.

M1.2/M1.3 and M2 initial slices: [billing/payment](BILLING-PAYMENTS.md), [network planning](NETWORK-PLANNING.md). Use the current cumulative branch specified below. Do not deploy individual stacked branches. No actual network changes or production release authorization.

## Integration branch and eventual deployment
Feature history remains cumulative. The current authorized development branch is `feat/m3-topology-telemetry`, with existing draft PR #6 based on `feat/m3-gis-topology`. Verify the remote HEAD and other agents' changes before editing or publishing; do not create another branch, force-push, retarget the PR, merge or deploy without the applicable approval. Earlier branch/PR references are historical checkpoints, not separate deployable applications. After separate release approval, deploy one exact integrated commit to the authorized environment, verify coordinated backup/restore, run ordered core migrations, build from lockfiles, restart only relevant services and smoke test. AAA and telemetry have separate schema and recovery procedures. Synthetic restore acceptance does not authorize their deployment. No GitHub Actions; all builds and tests remain in isolated LXC QA.
