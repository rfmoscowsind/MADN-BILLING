# V2 release candidate, migration rehearsal and pilot

This document records the completed authorized staging release and the remaining live/production gates. The active staging **application source is `e6d621cbcc721a9ddecea82287c597c2d8d9b463`**; it contains the one-file Tripay JSON-payload fix. The matching NOC/collector binary remains from `a57079abf6bb7f2ac59d050a3a987eb74aa49f8a`, because collector source did not change. This later branch update is documentation-only and is not a new application build or deployment. Complete artifact hashes and receipts remain in the private release manifest. Production cutover and real customer network/payment changes still require the owner's final approval.

Integration base: `a4a260bcc0094a911cbfd2ef1bf43e81384ae819`. The release commit and complete file hashes are recorded in the private artifact manifest and the development publication checkpoint. A concurrent development snapshot was preserved, and its useful changes were reconciled into the published schema and API. Earlier evidence remains attached to its recorded source; the final formatter-stable PHP snapshot separately passed 477 tests with 11,341 assertions and no failures or skips. Its fresh HTTP capture passed all 4,853 response validations, covered all 172 operations, and supplied successful responses for every one of the 52 V2 operations. Browser, collector load, restore and deployment results remain distinct gates below.

## As-built staging release

| Gate | Completed evidence |
| --- | --- |
| Artifact and deployment | All 6,431 packaged files verified before the application switch; private HTTPS health ready, exact built assets served and existing owner credentials retained. Old release and verified recovery artifacts preserved. |
| Core and AAA | Actual core 25 → 42 migrations preserved the original 53 tables' values and owner/RBAC/grants; 72 tables include 19 new empty tables. Actual AAA 10 → 12 upgrade preserved old data/ACLs; authentication daemon inactive. Fresh backups were actually restored before upgrades; clone upgrade/rollback checks passed. |
| Finite telemetry and recovery | Same 181 × 5,000 workload passed with 905,000 samples, 181 committed replays, zero missing rows and empty final spool; ingest p95 527.520 ms. Original deadlines and full durability retained. Actual collector database-outage recovery passed separately. |
| Private runtime smoke | Eight real staging browser cases passed. Enabled global FPM NOC reader returned missing/unknown state in 34.507 ms with verified TLS, no configuration overrides and no fabricated observations. |
| Callback-only ingress | Activation and reapply each passed 19 HTTP checks; actual scoped rollback passed five checks and restored the old callback-path 404. Existing public root and noncallback API remained unchanged. TriPay is now enabled in sandbox mode only; current audit confirmed GET 405 and invalid-signature POST 403 without a session cookie. No valid callback/payment was generated in that audit. |

These close the recorded staging gates; they do not close production merchant acceptance, independently approved CHR active-session checks, PPPoE/RADIUS/IPoE/IPv6 device acceptance, CPE/OLT or GIS/PON live acceptance, production mapping review, or final pilot/cutover approval. Billing scheduler, public registration, network discovery/provisioning, CPE and reversal resolution remain disabled. TriPay is sandbox-only. The finite synthetic workload is not a 5,000-production-subscriber capacity claim. Prior load, dependency, harness and auxiliary callback-probe failures remain preserved with their corrections in [the as-built QA record](QA-FULL-COMPLETION-20261220.md#v2-as-built-verification) and private evidence.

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

## Ordered staging procedure

The applicable gates below were executed for the application SHA recorded above. Retain this order for a future application candidate; this documentation-only update does not trigger another build or deployment.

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

The published integration base has 40 migration files; the deployed candidate has 42. Actual staging advanced from its 25-migration baseline to all 42 with preservation checks. Filenames and hashes in the frozen manifest define the upgrade. Do not overlay the alternate development snapshot's migrations with conflicting sequence numbers or model names.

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
| 000043 | Owned NAS inventory snapshots; observation does not authorize configuration adoption |
| 000046 | Verified plan-change rollback history and pending-work uniqueness; preserve original quotes, versioned desired state and explicit invoice correction |

AAA additions are separate SQL artifacts: `database/aaa/managed-profiles.sql` and `database/aaa/managed-circuits.sql`. Apply them only to the identified isolated AAA target after restore rehearsal. They do not authorize device profile adoption, live authentication changes or a second authentication authority.

Telemetry upgrades are separate from the financial core. The retained-v1 upgrade and retention/rollup SQL must run on the intended TimescaleDB instance with a preserved pre-upgrade backup. Purge requires verified aggregate coverage, capacity checks and actual restore evidence. Financial, authentication and audit history do not inherit raw telemetry expiry.

## Dependency gate and build toolchain

The isolated audit used unchanged Composer and npm locks. Composer 2.11.4 reported zero locked advisories and abandoned packages; npm 10.9.9 reported zero vulnerabilities. The first Composer 2.8.8 run also reported no project advisories but warned that the audit tool was outdated. The current official PHAR was downloaded and checksum-verified privately, and the same lock was audited again. The shared host installation was retained.

The first collector source scan used Go 1.26.3 and the vulnerability database dated 2026-12-16. It contained 35 affected advisory IDs, 24 with symbol traces, across the standard library and `golang.org/x/text` 0.29.0. JSON mode exited successfully despite those findings, so its exit code was never treated as a clean result. The official Go 1.26.12 archive was checksum-verified, `x/text` was updated to 0.41.0, and its required `x/sync` dependency to 0.22.0. Other module selections were retained. `go mod verify` passed and the patched source scan reported zero findings and zero affected advisory IDs against the same database timestamp.

After the final retained-aggregation change, the canonical collector received a fresh source scan with govulncheck 1.11.0 and Go 1.26.12. Module verification passed again. The symbol-level scan completed with zero findings and zero affected advisory IDs against the database timestamp `2026-12-16T21:59:06Z`; all 34 recorded Go/module/SQL inputs remained unchanged. Its source manifest has SHA-256 `af4d9c32d5385d8870f16ec22d72a3b75faa21ed3c590c1ea8fc8c69d4361e0e`. This closes the dependency scan for that exact source and toolchain; it does not replace the separate race, finite-load or outage-recovery gates.

| Immutable input or evidence | SHA-256 |
| --- | --- |
| `composer.lock` | `f125a64bbfff2b3a073f77509329805175f3e8ed8410f9f074d632ef94002c29` |
| `package-lock.json` | `834ea819e75f1e50f297ec5fd87cf629d8ad49a40ce73f4b52e4fddef1820afb` |
| Patched `collector/go.mod` | `41cb298435d8403a3825c6131c25b85796e5f3f2a146927a3648950f5818f47b` |
| Patched `collector/go.sum` | `6d004c33e563d56b43ea4ad3e531010ed74cf2ff446867cc51746fb403e847a3` |
| Official Go 1.26.12 Linux amd64 archive | `625e6b3f7170876645a980a9c5813c1bba8b3182ba2d06f002b8dcbb599b9f1f` |
| Patched collector audit JSON | `246c9393c4709dd5b4bb94954079a7e48f5f32a929d7c304cb480f6ddb90888b` |
| Final canonical collector audit JSON | `ad1de06a08476237104f40941ed8a9dffffcecec155c87cc113d9d81b2ad56ea` |

Use the verified Go 1.26.12 compiler for the final collector integration/race gates and release binary. Pin `GOTOOLCHAIN=local`, record `go version` and `go version -m` for the artifact, and verify the module inputs above before relying on this audit. A different compiler, module lock or materially changed collector source requires a new source scan. Retain the raw initial findings, tool provenance, download checksums and final reports privately. No vulnerability reproduction is part of this gate.

Primary tool references: [Composer audit](https://getcomposer.org/doc/03-cli.md#audit), [official Composer releases](https://getcomposer.org/download/), [npm audit](https://docs.npmjs.com/cli/v10/commands/npm-audit/), [govulncheck](https://pkg.go.dev/golang.org/x/vuln/cmd/govulncheck), and [official Go release history](https://go.dev/doc/devel/release#go1.26.12).

### Production PHP dependency preparation

A fresh owned lab builder prepared the production vendor from the unchanged Composer lock using the verified Composer 2.11.4 PHAR and PHP 8.4.28. Installation ran with development packages, scripts, plugins and network access disabled. Its 74 installed packages exactly matched the production lock selection; vendor content occupied 26,387,463 bytes. All 17 platform requirements and the framework/application autoload smoke check passed. License files and a separate license inventory were retained. The QA vendor's complete file/link fingerprint was unchanged.

The private preparation manifest has SHA-256 `040c1f482d7b079957d9cf63a7d46634414ae4eb45fb2f281568ce4e6467789c`; the production vendor tree fingerprint is `8902fc1db3928b0e0c7ed443f94dd90c2750971e406f066b462c6296d61c1519`. That preparation evidence was subsequently bound to the final frozen application, optimized autoloader, assets and binaries in the verified release artifact. The artifact and actual staging platform checks completed before promotion. The as-built deployment above supplies the final source/deployment result; this earlier vendor-only fingerprint does not replace the complete artifact manifest.

## Final isolated application evidence

The formatter-final application passed the complete Laravel suite: 477 tests, 11,341 assertions, and no failures, errors, skips or warnings. The actual compiled-Go bridge and Genie cases were enabled. The 204 public PHP files matched the local candidate before and after the run. Their manifest has SHA-256 `0520c79996da247659a186229f7c36699df021770b416fc7824563c1e1521969`.

The fresh capture from that complete run validated all 4,853 HTTP responses against the strict contract. All 172 operations were covered, including successful responses for every one of the 52 V2 operations. Validation compiled 1,545 schemas and resolved 1,476 local references; it found no schema failures, route gaps or coverage gaps. Subscription responses retain billing terms from the pinned product revision across create, list and idempotent replay. The earlier missing-field report remains preserved with its failed snapshot.

| Final application evidence | SHA-256 |
| --- | --- |
| Complete-suite HTTP capture | `fb720dda76ded98de801816c31381a0f6eed7851508fb3f78e0d951c71cf362b` |
| Complete-suite JUnit result | `4484eda36fddbc212dfe2d77d65c7fec394dd99ba4a8b805c5c91626a13e19b2` |
| Strict contract result | `03f616daccb77a9badd67f999116efe1b3088f0ca0765fec68bccb415fdbf6a7` |
| Validated OpenAPI document | `ad85b310d0100d369a07e15eb73821d577e804648e25ad8319265be58c88b40c` |
| Financial browser result | `15775e4774d327afc0cc13e7c303e227b1c5a310509bd8210389363ab5f40981` |

Six real Chromium suites completed 54 cases across administration, finance filtering/export, activation anchors, V2 workflows, customer usage and the additional financial flows. The five financial cases made 76 actual same-origin API readbacks/submissions and passed with no page errors, server errors, external requests or unexpected writes. They verified partial manual reversal with exact recovery debt, pay-first upgrade cancellation without changing the applied mapping, issued-postpaid compensation with an explicit refund record, and preservation of the original receipts and allocations. They queued no network work. An initial browser attempt stopped at a wrapped native-select label before any financial write; its evidence was retained. The retry corrected only that test selector, asserted the exact visible label, and retained the existing amount, immutability and deadline checks.

The customer-usage suite also exercised the actual Go/TimescaleDB bridge for hourly and daily buckets, gap/boundary handling, UTC ownership windows and exact integer traffic totals. Revocation cleared the customer's chart and a fresh authorized sign-in restored access. These browser results use separately owned synthetic data and establish isolated QA behavior. Actual payment-provider and device authorization remain distinct live gates.

## Evidence still tied to earlier snapshots

The preserved development snapshot completed a focused 73-test/1,168-assertion gate and earlier frontend checks. A later 105-test run had one portal assertion failure; that fix passed a targeted 12-test/144-assertion rerun, and its frontend typecheck/build completed with 99 modules. These are historical evidence, not a complete regression result for the current integration base or final combined candidate.

The earlier staging safety work restored actual core and AAA backups into separate owned clones and compared all table fingerprints (53 core and 10 AAA tables at that baseline). The final combined candidate subsequently passed clone upgrade/rollback, fresh actual restores, actual core/AAA upgrades, preservation checks and deployed health/browser verification. Keep those original backups, cloned results and the previous release; the active application is now the exact a57079a artifact recorded above.

The finite 181-poll, 5,000-session telemetry workload has its own evidence stream. Earlier attempts exceeded the original deadline, and the first isolated comparison found a missing runtime JIT library during quality validation; those failures remain preserved. The final complete run passed after runtime/resource corrections with exact source/toolchain/workload hashes, unchanged assertions, deadlines and durability. It closes this bounded load/recovery gate, not production capacity or a long-running service-level objective.

## Legacy data rehearsal

Read BILLINGNEW through a consistent read-only snapshot. Export only the approved fields needed for mapping, control totals and review into private storage on the authorized hosts. Passwords, encrypted credentials and provider secrets are excluded. Keep source data out of the repository, public artifacts, memory bodies and browser screenshots.

Run the completeness review first. Missing customer classification or site address requires explicit enrichment; coordinates do not establish either value. Static access and other adoption-sensitive rows remain visible for review and must never be silently discarded. Reconcile every source service, opening invoice, amount, date and rejected row. Paid historical invoices are not reintroduced as unpaid opening balances or fabricated payment records.

An approved isolated rehearsal imports into a dedicated target organization/database with external integrations disabled. Verify staged digest, counts, balances, deterministic replay and final reconciliation. Imported services remain `legacy_unbound`. Later binding requires fresh corroborated device/session identity and conflict review; import approval alone does not activate network service or transfer production ownership.

The canonical source-copy rehearsal completed bounded stage/commit/replay against the published schema plus migration 46, then actually restored both the populated database and its pre-import backup into separate isolated databases. All application-table fingerprints, sequence state, constraints, indexes, triggers and relation ownership/grants matched. Replaying the restored commit changed no data. The source bytes and copied application remained unchanged during the run.

The completeness endpoint retained unresolved source fields as review blockers before any explicitly labeled rehearsal mapping was introduced. Deleted and unsupported records remained excluded; contact normalization and quarantine applied only to the isolated copy. Every imported service remained unbound, with no billing account, installation order, portal binding, receipt, checkout or network intent. Detailed source counts, commercial totals, quarantine findings and snapshot/backup fingerprints remain in the private release evidence and durable operational checkpoint.

The first canonical restore comparison exposed equivalent PostgreSQL literal-array cast rendering in partial-index predicates. The verifier now compares planner-normalized predicate expressions while retaining complete index structure and validity/uniqueness flags. Failed evidence and databases were preserved; the successful run used separately named targets.

[LEGACY-REHEARSAL.md](LEGACY-REHEARSAL.md) contains the reusable procedure. Import and restore verification closes this lab gate; reviewed customer/commercial mappings, fresh ownership/binding and final production approval remain independent.

## Callback deployment and remaining provider gate

The exact HTTPS `POST /payment/tripay/callback` path is deployed after proxy-ownership and outstanding-transaction checks. Dashboard, general API, databases and internal services remain private; unrelated public routes retain their original responses. Verified upstream TLS, POST-only handling, the 16 KiB body bound, no-store and no Set-Cookie passed actual HTTP acceptance. Scoped routing rollback and reapply also passed; no shared proxy database was replaced wholesale.

TriPay remains disabled and the endpoint returns the expected application 503 until rotated sandbox credentials are supplied through the private secret mechanism. Never reuse exposed credentials merely because they belong to a sandbox. Actual provider creation/reconciliation/callback behavior, duplicate delivery, failure, mismatch and reversal handling still require sandbox verification without real money. Handler QA and deployed HTTP controls are distinct from that open provider LIVE VERIFIED gate.

## Rollback rehearsal procedure

Before accepting writes after a staging switch, verify the old release, private configuration and matching pre-upgrade database backups are restorable. Additive migrations intentionally preserve history and some refuse downward rollback; `migrate:rollback` is not the recovery procedure.

If a required smoke check fails before reopening writes, retain the failed candidate and logs, restore the matching old database/application set, and recheck owner continuity, migration inventory and health. After new writes exist, stop the affected workflow, preserve those writes and reconcile them before any restore. Prefer a forward correction when restoration would erase valid records. Do not delete the previous release, clones or backup payloads during the completion run.

## Production pilot proposal for final owner approval

Prepare a concrete approval package containing the final SHA/artifact manifest, acceptance checklist, tested restore procedure, remaining provider/device gates, exact pilot services and their source-to-target mapping. Production authority must remain with one billing/authentication system for each selected identity.

Start with a small named pilot whose service types have actual lab acceptance. A proposed initial batch is five reviewed services, followed by ten only after an agreed observation window (proposed: 48–72 hours), correct reconnect behavior and a completed reconciliation. Rehearse month-end and billing-boundary transitions before the first live cycle. The owner selects the actual services and cutover window; do not invent customer selections in this public document.

The unbound rehearsal inventory requires an explicit pilot selection. Resolve quarantined contacts, missing site/classification/grouping fields, commercial and speed mappings, and excluded static services' separate disposition. Re-read a consistent source snapshot at the approved cutover stop point and reconcile newly pending invoices or gateway codes; previous control totals apply only to their recorded snapshot cutoff.

Before each service joins the pilot, reconcile its current debt, paid invoices, product terms, IP reservations, device identity and installation/activation evidence. Verify the configured payment route and customer contact/binding. Record exact rollback ownership for the network object and accounting authority. Observe queue retries, failed callbacks, ledger totals, source freshness, reconnect behavior and customer portal access.

Stop expansion on unexplained ledger differences, duplicate authentication identities, stale/conflicting bindings, incorrect network restrictions, repeated queue failures, inaccessible customer records, or a failed restore/health check. Preserve evidence and keep the last verified authority in place while the discrepancy is resolved. A staging deployment does not itself authorize this pilot.
