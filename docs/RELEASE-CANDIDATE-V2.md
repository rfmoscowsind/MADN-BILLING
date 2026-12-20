# V2 release candidate, migration rehearsal and pilot

This document prepares the authorized isolated staging release. The final candidate SHA, artifact hashes and successful gate results belong in the private release manifest. An unfinished gate prevents promotion; it does not invalidate completed feature evidence or justify resetting the installation. Production cutover and real customer network/payment changes still require the owner's final approval.

## Candidate boundaries

Use the cumulative `feat/m3-topology-telemetry` branch and existing draft PR. Keep M3.2/M3.3 source and routes in the candidate. Build, test and package only in the authorized QA LXC. Do not run GitHub Actions. Preserve all private environments and account keys, and never copy QA credentials or synthetic database contents into the staging installation.

Track four distinct outcomes in the release manifest:

| Status | Evidence required |
| --- | --- |
| CODE COMPLETE | Accepted behavior is implemented, reachable through its intended UI/API, documented and reviewed at the recorded commit |
| QA VERIFIED | The exact candidate passes the applicable isolated functional, integration, concurrency, contract and browser gates |
| LIVE VERIFIED | The actual provider/device/runtime behavior has been observed under its independent authorization; simulation does not satisfy this status |
| DEPLOYED | The recorded candidate and artifacts are installed on the identified target, with migration inventory and deployment smoke evidence |

Per-NAS capability flags, provider credentials and independent device approval remain explicit requirements. A disabled adapter can be packaged and deployed; its operations must continue to explain the missing capability and must not imply live verification.

## Ordered staging gates

1. Freeze a source snapshot after all workstreams have stopped editing. Reconcile the shared tree with the remote branch, record changed files, and review migrations and secrets handling. Record every later fix as a new candidate; rerun the affected gate and then the final integration check.
2. In isolated PostgreSQL, run the complete Laravel suite with private HTTP response capture. Run the real multiprocess session, billing, payment and network/migration concurrency suites. The new correction paths must preserve receipt caps, idempotency and immutable financial history under competition.
3. Export the actual route inventory and validate captured responses against OpenAPI. Include the exact public callback alias, portal checkout projections, granular identity/lifecycle routes, financial workflows and network/retention additions. Record uncovered operations explicitly.
4. Typecheck and build the Vue application from the lockfile. Run real browser/API scenarios for owner administration, restricted staff, customer self scope, finance filters/exports, billing anchors, new compensation and lifecycle controls, dark-mode persistence and mobile layout. Retain existing GIS/NOC/optical compatibility coverage. Do not replace real API responses with success fixtures.
5. Run Go unit/integration/race tests with the actual QA compiler and PostgreSQL/TimescaleDB. Verify retained-v1 upgrade, aggregation gaps, configured retention, finite load and real sink-outage recovery. Record workload, duration, resource use, latency and loss/recovery counts; a short synthetic test is not a capacity promise for production.
6. Complete dependency audits and a focused review of the changed authorization, ledger, callback and managed-network boundaries. Keep raw provider/device secrets and private fixture credentials out of command output, screenshots and source.
7. Create fresh private core and AAA backups plus application/configuration backups. Restore the databases into separately named private clones. Compare table counts/data fingerprints, ledger totals, constraints, indexes, sequence state, owners and grants. Verify the old application archive by extraction and file/permission comparison. A list of backup files is insufficient.
8. Rehearse the exact candidate migrations against a clone of the actual staging database. External integrations and schedulers must be disabled. Compare existing account, membership, customer and financial rows with the pre-upgrade baseline, allowing only documented additive defaults/backfills. Verify restoration of the old schema from the preserved pre-upgrade backup.
9. Promote to staging using the verified procedure in `STAGING-RELEASE.md`. Keep the previous release and all recovery artifacts. Verify private HTTPS, secure sessions, actual database TLS, migration inventory, built assets and framework/core readiness. Record feature switches and smoke results before reopening staging.

## V2 migration map

The current candidate has 40 migration files. The observed older staging baseline has 25. Filenames and hashes in the frozen manifest, rather than this count alone, define the upgrade.

| Migration | Intended change and preservation requirement |
| --- | --- |
| 000026 | Persistent identity session revocation; existing identities remain intact |
| 000027 | Versioned billing isolation exceptions; default billing behavior remains governed by the existing policy |
| 000028 | Activation-based billing anchors with explicit defaults |
| 000029 | Scoped delegation, explicit customer portal bindings and recovery-operator authority; existing memberships receive the documented scope default |
| 000030 | Installation cancellation and proof-backed manual refund history |
| 000031 | Service termination and ONT-return history; debt and customer identity are retained |
| 000032 | Pinned subscription plan-change requests and versioned application history |
| 000033 | Compensation policies, batches and one-time service grants |
| 000034 | Manual refund/reversal corrections and recovery-invoice links |
| 000035 | Finance/plan-history indexes |
| 000036 | Verified network-release history and active reservation uniqueness |
| 000037 | Versioned telemetry retention settings |
| 000038 | Managed profile preview/confirmation/worker history with same-organization NAS ownership |
| 000039 | Verified circuit and IPv6 projections, observation epochs and compatible retained reservation constraints |
| 000040 | Compensation targeting an already issued postpaid invoice for explicit correction review |

AAA additions are separate SQL artifacts: `database/aaa/managed-profiles.sql` and `database/aaa/managed-circuits.sql`. Apply them only to the identified isolated AAA target after restore rehearsal. They do not authorize device profile adoption, live authentication changes or a second authentication authority.

Telemetry upgrades are separate from the financial core. The retained-v1 upgrade and retention/rollup SQL must run on the intended TimescaleDB instance with a preserved pre-upgrade backup. Purge requires verified aggregate coverage, capacity checks and actual restore evidence. Financial, authentication and audit history do not inherit raw telemetry expiry.

## Legacy data rehearsal

Read BILLINGNEW through a consistent read-only snapshot. Export only the approved fields needed for mapping, control totals and review into private storage on the authorized hosts. Passwords, encrypted credentials and provider secrets are excluded. Keep source data out of the repository, public artifacts, memory bodies and browser screenshots.

Run the completeness review first. Missing customer classification or site address requires explicit enrichment; coordinates do not establish either value. Static access and other adoption-sensitive rows remain visible for review and must never be silently discarded. Reconcile every source service, opening invoice, amount, date and rejected row. Paid historical invoices are not reintroduced as unpaid opening balances or fabricated payment records.

An approved isolated rehearsal imports into a dedicated target organization/database with external integrations disabled. Verify staged digest, counts, balances, deterministic replay and final reconciliation. Imported services remain `legacy_unbound`. Later binding requires fresh corroborated device/session identity and conflict review; import approval alone does not activate network service or transfer production ownership.

## Callback readiness

Keep the dashboard, general API, databases and internal services private. The intended public entry is the exact HTTPS `POST /payment/tripay/callback` path. Confirm current domain/proxy ownership and outstanding legacy transactions before routing that path. Preserve unrelated routes unless a separately reviewed change explicitly replaces them.

Use rotated sandbox credentials through the private secret mechanism. Never reuse exposed credentials merely because they belong to a sandbox. Validate the provider's actual sandbox creation/reconciliation/callback behavior, duplicate delivery, failure, mismatch and reversal handling without real money. Synthetic verification of the handler is recorded separately from provider verification. An unavailable safe secret must not stop independent development, but it leaves this live gate open.

## Rollback rehearsal procedure

Before accepting writes after a staging switch, verify the old release, private configuration and matching pre-upgrade database backups are restorable. Additive migrations intentionally preserve history and some refuse downward rollback; `migrate:rollback` is not the recovery procedure.

If a required smoke check fails before reopening writes, retain the failed candidate and logs, restore the matching old database/application set, and recheck owner continuity, migration inventory and health. After new writes exist, stop the affected workflow, preserve those writes and reconcile them before any restore. Prefer a forward correction when restoration would erase valid records. Do not delete the previous release, clones or backup payloads during the completion run.

## Production pilot proposal for final owner approval

Prepare a concrete approval package containing the final SHA/artifact manifest, acceptance checklist, tested restore procedure, remaining provider/device gates, exact pilot services and their source-to-target mapping. Production authority must remain with one billing/authentication system for each selected identity.

Start with a small named pilot whose service types have actual lab acceptance. A proposed initial batch is five reviewed services, followed by ten only after an agreed observation window (proposed: 48–72 hours), correct reconnect behavior and a completed reconciliation. Rehearse month-end and billing-boundary transitions before the first live cycle. The owner selects the actual services and cutover window; do not invent customer selections in this public document.

Before each service joins the pilot, reconcile its current debt, paid invoices, product terms, IP reservations, device identity and installation/activation evidence. Verify the configured payment route and customer contact/binding. Record exact rollback ownership for the network object and accounting authority. Observe queue retries, failed callbacks, ledger totals, source freshness, reconnect behavior and customer portal access.

Stop expansion on unexplained ledger differences, duplicate authentication identities, stale/conflicting bindings, incorrect network restrictions, repeated queue failures, inaccessible customer records, or a failed restore/health check. Preserve evidence and keep the last verified authority in place while the discrepancy is resolved. A staging deployment does not itself authorize this pilot.
