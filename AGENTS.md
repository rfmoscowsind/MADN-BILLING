# Agent instructions

This repo is a greenfield specification. Read README.md and docs/PRD.md before implementation, then docs/ARCHITECTURE.md, the relevant section in docs/MODULES.md and docs/API.md. Follow docs/ROADMAP.md. Check the actual branch, source, installed dependencies and tests before changing anything; docs describe target behavior, not existing code.

## Rules
- Implement one complete, testable vertical slice. Reuse framework conventions; no speculative abstractions, dependencies, service splits or generated empty modules. Start with M0. Do not rewrite BILLINGNEW.
- Treat confirmed PRD rules as requirements; OPEN items must stay configurable or blocked with a documented decision, never silently invented. API paths and schema names are proposed contracts: review conflicts before implementation, update docs with approved changes.
- Keep organization, account, service, network identity and asset separate. Enforce permission AND object scope at every server boundary; never trust an ID, role, payment callback or UI state alone.
- Money: integer IDR, transaction/unique constraints, immutable invoice snapshots, verified payment, idempotency, audit. Do not unlock on browser redirect. No partial payment or wallet.
- Use durable DB outbox and idempotent versioned jobs. Separate desired, applied and observed network state. Redis/cache is not durable authority. Collector is read-only; provisioning is a separate scoped writer. Never equate missing telemetry with offline.
- Existing network objects are external by default. No configuration write, deploy, migration of live data, credential rotation, mass disconnect, ONU authorization or deletion without separate explicit operator approval. Test using fixtures and isolated lab; document rollback.
- Repository is PUBLIC: never commit secrets, live management IPs, customer identities, credentials, raw exports, production logs or private operational findings. Use synthetic fixtures and env placeholders. Do not import private memory dumps.
- Use concise docs and meaningful tests; no fake results, dead UI actions, skipped security checks or unbounded polling. Mark known shortcuts with limits and upgrade conditions.
- Run relevant unit/feature/contract tests; PostgreSQL integration for money, auth, locking and migrations; frontend typecheck/build; Go tests/race checks for collector. Add regressions for new logic. Report exact commands, results, failures and untested conditions.
- Work in topic branch for feature changes, keep diff scoped, do not merge/deploy without user instruction. No broad refactor to implement one module.

## Task handoff
Before coding: identify milestone, requirement IDs, dependencies, affected paths, acceptance cases and assumptions. After coding: list changed files, migrations, API changes, tests and actual results, risks/rollback, next task. Update docs when contract changes. Do not mark DONE until acceptance tests pass; distinguish implemented from deployed.

Start with [roadmap M0](docs/ROADMAP.md), not all modules simultaneously.

## Test runner policy (2026-12-15)
Run builds and tests in an authorized isolated Proxmox LXC; do not add, dispatch or rerun GitHub Actions workflows. Keep synthetic databases and separate work directories. Report exact commit and test evidence, and never use production services or data.
