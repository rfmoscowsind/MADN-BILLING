# MADN ISP OS

Greenfield OSS/BSS platform for ISP customer management, billing, payments, network provisioning, monitoring and field operations.

**Status:** M0.1 foundation is being implemented on branch codex/m0-1-foundation. It is not deployed or production-ready. BILLINGNEW is a migration/reference source, not the codebase to rewrite.

## Start here

| Document | Purpose |
| --- | --- |
| [AGENTS.md](AGENTS.md) | Instructions for AI coding agents and contributors |
| [Product requirements](docs/PRD.md) | Confirmed business rules, defaults and scope |
| [Architecture](docs/ARCHITECTURE.md) | Component boundaries, database ownership, data flow and repository structure |
| [Module specifications](docs/MODULES.md) | Inputs, outputs, workflows, invariants and acceptance criteria per module |
| [API contract](docs/API.md) | Versioned REST routes, auth, request/response and integration contracts |
| [Implementation roadmap](docs/ROADMAP.md) | Dependency-ordered slices, acceptance gates and migration plan |

## M0.1 selected baseline

| Runtime | Version |
| --- | --- |
| Laravel | 13.17+ |
| PHP | 8.4 |
| PostgreSQL | 17 |
| Vue | 3.5 |
| Vite | 8.4 |
| TypeScript | 7.1 |
| Node.js | 24 LTS |

M0.1 contains a minimal Laravel/Vue app, a PostgreSQL user/session migration, liveness at /up, and a readiness endpoint at /api/v1/health/ready. It does not implement login, roles, customer records, payment or network integration; those belong to later slices.

**Staging note:** the three Step 00 CTs currently use Debian 12. Laravel 13 requires PHP 8.3 or newer, while Debian 13 supplies PHP 8.4. The app branch targets Debian 13/PHP 8.4; do not deploy it to the current Debian 12 CT until its runtime is upgraded or rebuilt.

## Local setup

Requirements: PHP 8.4 with pdo_pgsql, Composer 2, PostgreSQL 17, Node.js 24, npm.

Create a local PostgreSQL database and role named madn_billing, then:

1. Install dependencies: composer install
2. Copy .env.example to .env and set the local PostgreSQL password.
3. Generate the local app key: php artisan key:generate
4. Build frontend assets: npm ci then npm run build
5. Apply the initial schema: php artisan migrate
6. Run Laravel and Vite in separate terminals: php artisan serve and npm run dev

Never commit .env, generated app keys, customer data or live network settings.

## Health

- GET /up: framework liveness.
- GET /api/v1/health/ready: checks application-to-PostgreSQL connectivity and returns only ok or unavailable.

## Architecture direction

Laravel modular monolith + Vue/TypeScript, Go read-only network collector, PostgreSQL business database, independent PostgreSQL AAA database, separate TimescaleDB telemetry instance, Redis/Horizon, FreeRADIUS and MikroTik local policy projection, GenieACS and multi-vendor OLT adapters. Proxmox LXC; no unnecessary distributed platform.

The repository is public. Keep actual network addresses, device inventories, credentials, customer data, production exports, private incident evidence and sensitive configuration in authorized private systems only. Use synthetic examples in source, documentation and tests.

