# MADN ISP OS

Greenfield OSS/BSS platform for ISP customer management, billing, payments, network provisioning, monitoring and field operations.

**Status:** M0.1 foundation is implemented on branch codex/m0-1-foundation and is being verified in isolated LXC QA. It is not deployed or production-ready. BILLINGNEW is a migration/reference source, not the codebase to rewrite.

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

**Verification:** use an isolated non-production LXC and `scripts/qa-lxc.sh`. No GitHub Actions workflow is used. The optional migration step must point only to a fresh QA PostgreSQL database.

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

## LXC QA

Run as a non-root account in an isolated LXC with PHP 8.4, Composer 2, PostgreSQL 17 and Node.js 24 on `PATH`:

```sh
bash scripts/qa-lxc.sh
```

To include the initial PostgreSQL migration, set `QA_DB_DATABASE` and `QA_DB_USERNAME` to a fresh, isolated QA database and run `bash scripts/qa-lxc.sh --migrate`. The script does not use an application `.env` for migration overrides.

## Health

- GET /up: framework liveness.
- GET /api/v1/health/ready: checks application-to-PostgreSQL connectivity and returns only ok or unavailable.

## Architecture direction

Laravel modular monolith + Vue/TypeScript, Go read-only network collector, PostgreSQL business database, independent PostgreSQL AAA database, separate TimescaleDB telemetry instance, Redis/Horizon, FreeRADIUS and MikroTik local policy projection, GenieACS and multi-vendor OLT adapters. Proxmox LXC; no unnecessary distributed platform.

The repository is public. Keep actual network addresses, device inventories, credentials, customer data, production exports, private incident evidence and sensitive configuration in authorized private systems only. Use synthetic examples in source, documentation and tests.
