# Integrated application release to isolated staging

This procedure upgrades an existing, explicitly authorized staging installation. It does not authorize a production release, device access, collector enrollment, provisioning, payment processing or changes to AAA. Preserve the existing owner and private configuration. Keep deployment manifests, database copies, account identifiers and operational evidence outside this public repository.

The V2 source candidate contains **42 Laravel migration files**, including both distinct `000021` files and no `000025` file. The observed staging baseline has 25 applied files; its candidate upgrade therefore adds 17 files: `000026` through `000040`, plus `000043` and `000046`. Recompute the exact pending filenames from the final commit and the target migration ledger before execution. See the [V2 release and pilot gates](RELEASE-CANDIDATE-V2.md), [development prerequisites](DEVELOPMENT.md), [identity policy](IDENTITY-SECURITY.md), [NOC runtime contract](NOC-APPLICATION.md) and [telemetry correlation contract](M3-TELEMETRY-CORRELATION.md). Source inventory is not deployment evidence.

## Release manifest and artifacts

Record these facts in the private release manifest before changing the installation:

| Item | Required evidence |
| --- | --- |
| Source | Exact commit and tree, clean release checkout, reviewed diff and accepted test results for that source |
| Dependencies | Hashes of `composer.lock`, `package-lock.json` and `collector/go.sum`; recorded PHP, Composer, Node/npm and Go versions |
| Runtime artifacts | Hashes of the packaged application/vendor tree, `public/build/manifest.json` and its assets, and the matching `noc-query` executable |
| Target | Confirmed isolated application/core database, current release and complete `migrations` table; no secrets in command arguments or public output |
| Recovery | Private verified core backup, preserved private environment/application key, previous application/assets/bridge, restore evidence and write-free cutover boundary |
| Outcome | Exact migration and smoke commands, results, deployment time, disabled features and outstanding device acceptance |

Build in the authorized isolated build LXC using the checked-in locks: `composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader` for the runtime package, `npm ci`, the required TypeScript/Vite checks, and `go build -trimpath -o <private-artifact-path> ./cmd/noc-query` from `collector/`. Ship production Composer dependencies and built assets; omit `.env`, `public/hot`, `node_modules`, test databases and private QA files. The bridge must come from the same source release even when NOC is disabled. It has no version-command interface; identify it by the build manifest and executable hash.

The source requires PHP 8.4 with PDO PostgreSQL and Laravel extensions, Node 22.12+ for builds, and the Go toolchain specified by `collector/go.mod`. Use the dedicated HTTPS proxy/FPM runtime. Laravel's development server and Vite's development server are not staging ingress.

Install application code and the bridge outside directories writable by the HTTP worker. Allow the worker only the existing required cache/storage/session access and executable access to the trusted absolute bridge path. Preserve staging runtime configuration rather than copying `.env.example` over it.

## Private configuration

Before caching configuration, verify effective settings in the intended application release without printing their secret values:

- Preserve `APP_KEY` and any configured previous keys. Rotating them during an upgrade can make encrypted MFA, sessions and network credentials unreadable. Do not run `key:generate`.
- Set the actual HTTPS staging `APP_URL`, `APP_ENV=staging`, `APP_DEBUG=false`, database sessions, `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true`. Keep the staging session cookie scoped to its own host. Verify proxy/FastCGI HTTPS handling with the real browser origin.
- Point the core connection only at the authorized staging database. Check both `DB_URL` and the individual `DB_*` settings; a stale URL can override otherwise correct fields. Keep private credentials out of source and shell history. Use the approved database role for migrations.
- Keep public registration, billing scheduling, network discovery/provisioning, CPE reads and payment integration disabled for this release unless separately authorized. Relevant switches are `MADN_PUBLIC_REGISTRATION`, `MADN_BILLING_SCHEDULER_ENABLED`, `MADN_NETWORK_DISCOVERY_ENABLED`, `MADN_PROVISIONING_ENABLED`, `MADN_CPE_ENABLED`, `TRIPAY_ENABLED` and `TRIPAY_REVERSAL_RESOLUTION_ENABLED`.
- Keep `MADN_NOC_ENABLED=false` until all prerequisites below are verified. Installing the executable does not enable a collector or start a worker. Do not add scheduler, provisioning, queue or collector services as a side effect of this upgrade.

Configuration cache files may contain resolved secrets: protect them as private runtime artifacts and build them with the target environment. Do not ship configuration cached for the build/test environment. Rebuild the target cache and reload only the relevant FPM/application service after the release is selected.

### Telemetry availability

GIS persistence, manual observations and optical scenarios do not require a telemetry database. An accessible staging application can therefore retain disabled NOC while those features are accepted. Report automatic telemetry acceptance as pending; missing or disabled telemetry must remain unavailable/unknown.

Enabling NOC additionally requires an isolated telemetry target at schema version 3, a dedicated SELECT-only role, the matching trusted bridge, and the same private 32-byte base64 identity key used to write that target's evidence. The Go connection accepts only database names `madn_telemetry` or `madn_telemetry_test`; use a separate isolated instance if necessary rather than borrowing an active test database. Unix sockets or verified TLS are required by the bridge. Grants and process limits are specified in [NOC-APPLICATION.md](NOC-APPLICATION.md).

Use clearly synthetic, correctly scoped evidence and confirmed synthetic bindings for a staging telemetry demonstration. Do not fabricate observations for real services or silently connect staging to live collector data. Check execution and database access under the actual FPM account; a successful CLI query under another account is insufficient. Verify observed, reported-session-end and unknown results separately, plus generic unavailability on bridge failure. This is additional runtime acceptance, not a reason to repeat already accepted TimescaleDB or live-device tests.

## Upgrade rehearsal from the existing database

1. Compare hashes of every already-applied migration file with the release artifact. Laravel will not rerun an edited historical migration. Any mismatch needs investigation before an upgrade.
2. Prepare a private consistent core backup and restore it into a separately named, disposable database on the existing authorized isolated database server, or in an explicitly authorized QA environment. Prefer the same-server clone when moving the backup would expose private data. Keep the payload on its authorized host; tool output is not a backup transport. Validate the target identity before every restore/migration command. Do not use the staging database or an active regression-test database for rehearsal.
3. Point an isolated copy of the exact release and its private environment at that clone. Disable every external integration and scheduler. Confirm that no stale `DB_URL`, cached configuration or process environment still selects staging.
4. Record privacy-preserving baseline counts/fingerprints for the migration ledger, existing owner/users, memberships, roles, permissions and business rows. Do not reset passwords, verify phones silently, bootstrap an owner, reseed data or alter existing authorization.
5. Run `php artisan migrate:status`, then `php artisan migrate --force` on the clone. Compare the exact pending filenames with the frozen release manifest; the V2 candidate expects 42 applied files afterward. Confirm preserved owner identity/authentication state and grants, unchanged existing business records apart from the documented schema defaults/backfill, and the added tables/indexes/immutability triggers.
6. Complete an actual restore into another empty disposable database from the preserved pre-upgrade backup and verify the original schema and baseline again. A backup listing or an empty-database migration is not restore or upgrade evidence. Keep comparisons on the authorized host and emit only counts/check results, not rows or identity fingerprints. Remove any temporary clone-only access rule when rehearsal ends. Retain the private command outcomes; publish only sanitized results.

Never run `migrate:fresh`, `migrate:refresh`, a destructive test runner or bootstrap/reset commands against staging. Existing regression tests remain confined to their separately guarded test databases.

The following table records the earlier M3 upgrade. These files may already be applied; use the target ledger rather than rerunning them. V2 additions are documented in the linked release plan.

| Earlier migration | Upgrade behavior |
| --- | --- |
| `000015_create_recurring_discounts` | Adds discount history and active-discount uniqueness |
| `000016_create_invoice_adjustments_and_rollovers` | Adds invoice credit/net and schedule fields, rebuilds recurring uniqueness, and adds correction/rollover history |
| `000017_snapshot_financial_hold_debts` | Backfills debt snapshots for existing unreleased financial holds at their original Jakarta cutoff date |
| `000018_add_network_address_modes` | Defaults existing allocations/intents to fixed PPPoE and adds address-mode fields/constraints |
| `000019_create_legacy_imports` | Widens subscription/invoice checks and adds import/source-key history |
| `000020_create_ipv6_ipam` | Adds IPv6 pools/reservations and their scope constraints |
| `000021_add_postpaid_issuance_policy` | Adds earned-issuance defaults and explicit issuance basis |
| `000021_allow_multiple_payment_refunds` | Replaces one-refund uniqueness with a payment-history index |
| `000022_create_provider_reversals` | Widens reversal-related checks and adds reversal accounting history |
| `000023_create_network_topologies` | Adds saved graphs, immutable revisions, node projection and unique service assignments |
| `000024_create_topology_observations` | Adds immutable field evidence and a binding-lifecycle lookup index |

These migrations include regular table/index locks, constraint validation and a stored invoice expression. Drain application writes during cutover. Several migrations intentionally refuse downward rollback; a later failure can leave earlier successful migrations applied. Do not use `migrate:rollback` as the release recovery plan.

## Apply and accept the staging release

After the clone rehearsal passes, place only the staging application in maintenance, drain in-flight writes, and take the final write-free core backup. Preserve the previous application/assets/bridge and private environment. Select the reviewed artifact, mount the existing private configuration, clear obsolete release caches, confirm the target again, run the same ordered migration command, and create the target configuration cache. Verify the exact final migration inventory before reopening ingress. Reload only the affected application service. Additive AAA schema changes, when needed for the V2 adapters, require their own backup and clone rehearsal; do not restart a shared AAA service or change live device authentication as part of the application switch.

Use the existing owner's sign-in and MFA policy. Owners obtain the current implemented permission set from `OrganizationAccess`; custom role grants remain unchanged. No bootstrap or permission backfill is required. Record an unavailable credential as an unperformed interactive check, not a reason to reset the account.

The staging acceptance is limited to deployment-specific risks:

- HTTPS loads the built application and assets; the session cookie is secure/HTTP-only, same-origin CSRF works, sign-in persists across navigation, and logout removes access. Confirm the existing owner and organization; do not expose their values in public evidence.
- `/up` and `/api/v1/health` pass, alongside the completed migration inventory. Health only proves framework/core-query availability; it does not prove all migrations, telemetry or devices are ready.
- Check scoped GIS/NOC navigation with existing permissions. Anonymous API access is denied; any already authorized synthetic read-only actor cannot mutate topology, and cross-organization object references remain inaccessible. Do not widen current staff grants to complete a smoke check.
- A clearly synthetic saved topology can be created/reloaded, version conflicts remain visible, and manual evidence remains distinct from automatic session evidence. Confirm the application restart preserves the saved data. Reuse accepted regression evidence for deeper graph/locking/optical behavior.
- With NOC disabled, no panel implies online/offline or a confirmed cable fault. If telemetry is separately enabled, run the bounded source-specific fixture checks described above. CHR, CPE and OLT validation remains a separate gate.
- Record that unrelated integration switches and services remain unchanged. No browser action in the automatic correlation panel should issue a device or business mutation.

Keep ingress in maintenance if a required deployment check fails. Restore the previous application/assets/bridge and matching private configuration plus the verified core backup when recovery requires the old schema. Do not restore over post-cutover writes without an explicit reconciliation decision; preserve those records and prefer a forward correction. Recheck health, original migration inventory and owner continuity after a restore. A staging pass does not authorize production deployment.
