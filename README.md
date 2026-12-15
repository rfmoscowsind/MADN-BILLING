# MADN ISP OS

Greenfield OSS/BSS platform for ISP customer management, billing, payments, network provisioning, monitoring and field operations.

**Status:** specification / feature-scope freeze, 15 December 2026. M0.1 foundation candidate is in development; this is not a production-ready application. BILLINGNEW is a migration/reference source, not the codebase to rewrite.

## Start here

| Document | Purpose |
| --- | --- |
| [AGENTS.md](AGENTS.md) | Instructions for AI coding agents and contributors |
| [Product requirements](docs/PRD.md) | Confirmed business rules, defaults and scope |
| [Architecture](docs/ARCHITECTURE.md) | Component boundaries, database ownership, data flow and repository structure |
| [Module specifications](docs/MODULES.md) | Inputs, outputs, workflows, invariants and acceptance criteria per module |
| [API contract](docs/API.md) | Versioned REST routes, auth, request/response and integration contracts |
| [Implementation roadmap](docs/ROADMAP.md) | Dependency-ordered slices, acceptance gates and migration plan |

Read AGENTS.md first. Implement one vertical slice at a time; do not infer production readiness from design documents or invent business rules that are still marked OPEN.

## Architecture direction

Laravel modular monolith + Vue/TypeScript, Go read-only network collector, PostgreSQL business database, independent PostgreSQL AAA database, separate TimescaleDB telemetry instance, Redis/Horizon, FreeRADIUS and MikroTik local policy projection, GenieACS and multi-vendor OLT adapters. Proxmox LXC; no unnecessary distributed platform.

The repository is public. Keep actual network addresses, device inventories, credentials, customer data, production exports, private incident evidence and sensitive configuration in authorized private systems only. Use synthetic examples in source, documentation and tests.

## Development

See [local development and test instructions](docs/DEVELOPMENT.md). [Implemented API contract](contracts/openapi.yaml) covers foundation readiness only. Business contracts in docs/API.md are proposals until implemented and tested.
