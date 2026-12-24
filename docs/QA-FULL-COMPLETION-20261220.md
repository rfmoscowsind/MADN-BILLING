# Cumulative completion-run QA — 20 December 2026

> The V2 section below records the completed staging release. The explicitly historical report that follows remains attached to `aefd3899c1df8b0069f15b5012b0b6f8d82f784e` and its implementation snapshots. See [the V2 acceptance ledger](FULL-COMPLETION-V2.md) and [release record](RELEASE-CANDIDATE-V2.md) for the current scope and remaining live gates.

## V2 as-built verification

The active staging **application SHA is `e6d621cbcc721a9ddecea82287c597c2d8d9b463`**. It contains the one-file Tripay JSON-payload correction in `app/Domain/Billing/TriPay.php`; the NOC/collector binary remains the matching unchanged `a57079abf6bb7f2ac59d050a3a987eb74aa49f8a` build. Later documentation-only branch heads must not be reported as installed application SHAs.

| Final gate | Observed result |
| --- | --- |
| Isolated application and contract | 477 tests / 11,341 assertions; four concurrency suites; 4,853 strict response validations, 172 operations and all 52 V2 success cases. Isolated browser 54 cases and Go race 32 cases passed; locked dependency audits were clean. |
| Unchanged representative telemetry workload | 181 polls × 5,000 synthetic sessions, 905,000 samples and 181 committed replay checks. Zero missing polls/samples, zero final spool files/bytes; ingest p95 527.520 ms. One cycle overrun and one delayed poll were recorded. Current collector actual database stop/start recovery also passed. |
| Actual core upgrade | Fresh backup actually restored before migration; 25 → 42 migrations, 53 → 72 tables, 19 new empty tables. Original values/history, owner/users/RBAC, grants and expected sequence state were preserved. Clone upgrade and old-schema restore/rollback rehearsal passed. |
| Actual AAA upgrade | Fresh backup actually restored before additive 10 → 12 table upgrade. Original schema/data/ACLs and sequence state preserved; new tables empty. Authentication daemon remained inactive. |
| Actual staging browser | Eight cases passed through the existing owner's real sign-in: pinned HTTPS and exact build assets, secure session/CSRF, six desktop and mobile navigation sections, dark mode, logout and revoked-session rejection. 51 API responses; no page/server/asset errors or business writes. Actual empty states were retained. |
| Enabled FPM NOC read path | Active global configuration, no per-request overrides; packaged reader used verified TLS and returned missing/unknown state in 34.507 ms. No observation or customer data was fabricated. |
| Public callback routing | Callback-only activation 19 checks, actual rollback 5 checks plus old-path GET 404, and reapply 19 checks passed. The earlier disabled-provider POST 503/size-limit checks remain historical evidence. Current sandbox-enabled staging GET returns 405 and a synthetic invalid-signature POST returns 403 without Set-Cookie. No valid callback/payment was generated during the 21 December audit. |

The telemetry workload retained its 301-second context, 10-second drain bound and six-minute Go test timeout, with `fsync`, `synchronous_commit`, `full_page_writes` and JIT enabled. Source, workload and assertions were unchanged. The finite synthetic result does not establish a production subscriber capacity, multi-device fan-out limit or long-running service-level objective.

Earlier failed load trials remain evidence: storage/resource contention exceeded the original bound; a subsequent isolated run reached its quality phase but found a missing JIT library. Correcting the owned runtime dependency and resource placement allowed the same complete workload to pass. Success is not attributed to the WAL-buffer adjustment alone. The first staging-browser attempt used an incorrect same-origin CSRF expectation; the installed Laravel 13 [origin verification and token fallback](https://laravel.com/php/docs/13.x/csrf#origin-verification) justified correcting only the private helper, retaining the required 419 fallback check and preserving the failed result. An auxiliary callback rollback probe also failed an unclassified status assumption; its log was retained, and a subsequent bounded verified-TLS GET established the old 404 response. No failure was silently converted into a pass.

**Open live/production gates:** independently verify sandbox credential rotation before production, configure and validate the production merchant/callback separately, obtain independent CHR active-session approval, and complete device-specific PPPoE/RADIUS/AAA/IPoE/IPv6, CPE/OLT and GIS/PON acceptance. Review production mappings, pilot selection and final cutover approval. TriPay is enabled in sandbox mode only; sandbox tests are not production acceptance. Private administration and internal services remain private. Detailed receipts, inventories and failed-run artifacts remain outside this repository.

## Historical pre-V2 report

The remainder records implementation and isolated synthetic verification at the earlier cumulative M0–M3.1 checkpoint. At that time, all eight milestones were **PARTIAL against their complete PRD scope**. Those historical limitations are not a replacement for the current V2 ledger above. Passing the earlier slices did not establish every product requirement, live integration or production readiness.

| Publication context | Value |
| --- | --- |
| Starting commit | `90d7193e9437895153ca9270cea12f3e562bd2a0` |
| Existing cumulative branch | `feat/m3-topology-telemetry` |
| Review | [Draft PR #6](https://github.com/rfmoscowsind/MADN-BILLING/pull/6) |
| Execution environment | Authorized isolated QA LXC, synthetic core/AAA/telemetry databases and browser fixtures |
| Publication boundary | Development-branch publication only; final remote commit verification is recorded with the PR and delivery report |

The run preserved the existing frontend features and M3.2/M3.3 interfaces. It did not redesign the admin/customer experience, merge `main`, deploy an application, alter a production device, migrate real customers, move real funds, or run GitHub Actions. Live acceptance remains separate from the synthetic results. Private operational coordinates, credentials, raw captures and continuation records are deliberately excluded from this public document.

The requirement references are [PRD](PRD.md), [modules](MODULES.md), [roadmap and release gates](ROADMAP.md), and [API contract notes](API.md). Earlier QA sections in domain documents are historical checkpoints; they must not override the dated evidence here.

## Milestone assessment

| Milestone | Full-PRD status | Implemented and exercised slices | Remaining scope or acceptance boundary |
| --- | --- | --- | --- |
| M0 — Foundation, Identity, RBAC | **PARTIAL** | Laravel/Vue foundation, real PostgreSQL, organization/action permissions, tenant/object checks, owner protection, MFA/operator-assisted verification and reset, recovery codes, audit and role-management UI, opaque session inventory, durable revocation/logout, identity-wide login throttling and stale-session races | Area/POP/NAS/assignment segmentation and delegated administration remain outstanding. Verified delivery, contested-phone handling, all-factors-lost and last-owner recovery require approved policy. Public registration stays disabled; multi-instance cache/rate-limit acceptance is not established. |
| M1.1 — Customer Management | **PARTIAL** | Accounts, multiple locations/services, versioned products, pinned subscriptions, scoped idempotent installation orders, fee timing, separate manage/approve permissions, preapproval cancellation, required-payment gating and confirmation/readback-gated activation | Verified portal user-to-customer/service binding, postapproval cancellation/termination and their coordinated commercial/refund decisions remain outstanding. Separate manual refund records already exist; physical ONT/device acceptance remains external. |
| M1.2 — Billing Engine | **PARTIAL** | Pinned monthly calendars, integer proration, configured or activation-derived initial anchor with customer precedence, month-end behavior, explicit first-period/resume choices, earned/lead postpaid modes, discounts, independent holds, reviewed corrections, recurring replay protection, audited per-service isolation exceptions | Package upgrade/downgrade and general manual outage compensation remain absent. Dependent add-ons and broader product lifecycle behavior are not implied. Business defaults and live restriction/restoration acceptance still require their existing decisions and gates. |
| M1.3 — Payment & Finance | **PARTIAL** | Whole-invoice manual/VA settlement, separate excess and gateway fees, capped verified external-refund records, supported clean full-principal reversal/recovery workflow, ledger summary, invoice due/status and payment method/WIB-date filters, bounded CSV exports, true PostgreSQL payment contention | Real TriPay sandbox behavior remains unverified. Partial/mixed reversals, fee returns and complex correction histories remain under review. Due-soon/grace/isolation cohorts, collection-rate/area reporting and the complete requested dashboard/drilldown are not implemented. |
| M2.1 — NAS & IPAM | **PARTIAL** | Scoped network inventory and external-profile mapping, supported address planning/reservations, collision constraints, synthetic discovery and concurrent fixed-IP/pool-conflict checks | Actual external occupancy, NAS capability/firmware acceptance, confirmed termination/address release and the complete access-mode matrix remain incomplete. IPv6 planning does not establish executable provisioning; existing external objects are not automatically managed. |
| M2.2 — AAA & Provisioning | **PARTIAL** | Versioned outbox, separate desired/applied/observed states, managed PPPoE local/RADIUS dual-write and verification, independent holds, bounded retries and drift/admission regressions | Authorized CHR testing of same-user local precedence, Access-Reject versus unavailable-server behavior and real isolation walled garden remains separate. IPoE trusted-circuit/anti-spoof and complete static/hotspot/access-mode behavior remain gated or unimplemented. |
| M2.3 — Import & Migration | **PARTIAL** | Synthetic dry-run/mapping/import reconciliation, unbound inventory, explicit fresh ownership-evidence binding, source-timestamp preservation, freshness recheck after lock admission and concurrent import conflict/replay coverage | Static imports need an explicit adapter/management decision; real legacy mapping, model-specific ACS HTTPS proof, approved pilot/cutover and real-data reconciliation remain outstanding. Fresh binding admits evidence; it does not automatically adopt an unmanaged object. No real customer migration occurred. |
| M3.1 — TimescaleDB & Collector | **PARTIAL** | Source-read-only collector with destination ingestion, scoped reads, quality/gap/reset/dedup/spool/history behavior, Go race and PostgreSQL integration, actual TimescaleDB schema/restore and finite periodic benchmark | Representative sustained multi-source capacity, cold-query behavior, retention/operations/HA and device-model acceptance remain unproven. Retained-data telemetry v1-to-v2 migration is not provided. Firmware counter direction and vendor accounting above 4 GiB remain unverified; no production subscriber capacity is claimed. |

## Changes in this run

### Identity and network safeguards

Session revocation and logout now retain a durable revocation decision, so deleting a session row is not the only protection against a concurrent writer or retained session state. Protected requests check that decision and session inventory excludes revoked entries. Login throttling retains its IP limit and applies the identity limit across IP addresses.

The already-loaded database session handler updates zero rows after its row is deleted; it does not naturally recreate that row. The additional durable check covers retained payload presented through a fresh handler or explicit row recreation. It does not cancel an operation that was already authorized and in flight.

Network/collector changes tighten scoped read-only behavior, honor discovery gates before external reads, preserve source observation time during binding reverification, and recheck freshness after transaction admission. Synthetic provisioning regressions cover the supported state transitions without treating an intended configuration as proof of an applied device state.

### Billing and finance

- Per-service automatic financial-isolation exceptions have an explicit reason, optional inclusive WIB expiry, optimistic version and audit record. Editing an exception never releases an existing financial/manual/security/cuti hold, creates a billing pause, erases debt, or requests reactivation. Actual active service continues to accrue its normal charges.
- Organization policy can explicitly select `anchor_mode=activation_day`; the default remains `configured`, and a non-null customer day wins. Enrollment stores the resolved day and initial provenance. Existing accounts keep their calendar. Subscription preview uses the same resolver after date validation. See [activation-anchor behavior and rollback](ACTIVATION-ANCHOR.md).
- Invoice lists support status and due-date ranges. Payment lists support method and inclusive WIB verification-date ranges. Unfiltered behavior and the all-time finance summary retain their existing meanings.
- CSV exports share the list queries, authorization and ordering. They export all matching rows up to 10,000 and reject overflow with 422. A `page` argument is rejected. Fixed columns, integer IDR, literal-safe text, static filenames, UTF-8/CRLF and `no-store` headers are checked; no phone/email/address/operator/private-reason columns are added.
- Hold-release and discount-closure responses use a fresh scoped query after an update. This fixes a real PostgreSQL query-builder response defect that returned an internal `ctid` projection instead of the complete public record. Mutation rules, locks, audit and idempotency remain unchanged.

Money continues to use integer IDR, whole-invoice allocation, verified receipt evidence, unique request/reference/allocation constraints and transactional organization locking. Historical invoice face amounts and original payment allocations are preserved; corrections, refunds and provider reversals use their distinct recorded movements. No redirect establishes payment, no wallet is introduced, and no refund endpoint transfers money.

Clean operator-reviewed full-principal reversal, linked manual-only recovery invoices and the active-service policy were already approved and implemented before this run. They are not listed as wholly unresolved. Unsupported partial/mixed reversals, fee policy, prior monetary corrections/refunds, missing receipts and unearned/unreconciled periods remain under review. See [TriPay boundaries](TRIPAY.md) and [billing/payment behavior](BILLING-PAYMENTS.md).

### Dependency maintenance

The recorded Composer audit initially reported **28 advisory entries, 27 unique advisories across seven affected packages**: 8 high, 15 moderate and 5 low entries. The supported dependency update changed eight locked packages. The subsequent Composer audit reported **0 advisories**; npm audit also reported **0**. These are the audit results at this checkpoint, not a permanent assertion that the application has no vulnerabilities.

| Locked package | Before | After |
| --- | --- | --- |
| `guzzlehttp/guzzle` | 8.7.0 | 8.8.1 |
| `guzzlehttp/psr7` | 3.6.1 | 3.6.2 |
| `symfony/error-handler` | 8.2.1 | 8.2.2 |
| `symfony/http-foundation` | 8.2.1 | 8.2.2 |
| `symfony/http-kernel` | 8.2.1 | 8.2.2 |
| `symfony/mailer` | 8.2.1 | 8.2.2 |
| `symfony/mime` | 8.2.1 | 8.2.2 |
| `symfony/routing` | 8.2.1 | 8.2.2 |

Laravel remains **13.47.0** and PHPUnit remains **12.5.48**. Typecheck and the production build passed on the final Vue/TypeScript source before the PHP dependency update; that frontend source did not change afterward. All four browser suites, the final backend/contract run and all three concurrency runners passed after the dependency update.

## Verification inventory

Counts are kept by evidence type. PHPUnit cases, Go parent/subtests, concurrent scenarios, browser scenarios, contract responses and restore acceptance cases are not added into one misleading total.

| Verification | Recorded result | Scope and limits |
| --- | --- | --- |
| Final backend PostgreSQL regression | **364 tests, 8,113 assertions; 0 errors, 0 failures, 0 skipped** | Completed after the dependency update. JUnit duration **172.239245 seconds**; PHPUnit-reported duration **172.328 seconds**. |
| Final actual-response contract capture | **3,208/3,208 responses passed; 120/120 operations declared, routed and covered** | **351 operation/status pairs**, **1,058 compiled schemas**, **1,004 local references**, **2 expected absent-route error envelopes**; 0 unobserved operations, missing operations or schema failures. Captured from the final backend run. |
| PHP formatting | **PASS — 142 files** | Formatter check, not a functional test count. |
| Frontend | **PASS — typecheck and production build; 82 modules** | Final Vue/TypeScript source before the PHP dependency update; frontend source unchanged afterward. |
| Core browser | **10 passed, 0 failed, 0 skipped** | Real Chromium login/session/revocation/logout and isolation-exception UI/API; 0 page errors and external requests. |
| Finance browser | **12 passed, 0 failed, 0 skipped** | Real filters/reset, reader scope and **2 actual CSV downloads**; unchanged summary; 0 financial writes, page errors and external requests. |
| Activation-anchor browser | **8 passed, 0 failed, 0 skipped** | Real policy/customer forms and hypothetical preview; only permitted synthetic policy changes; 0 page errors and external requests. |
| M3.2/M3.3 GIS/optical/topology browser compatibility | **11 passed, 0 failed, 0 skipped; process exit 0** | Actual application/API with synthetic data: 400px mobile, full GIS, custom FBT, scenario isolation, OPM, correlation, stale versions and replay. **47 network requests**; 0 JavaScript errors, blocked external origins or programmatic 429 retries. Direct CPE/OLT UI and live-device behavior are not covered by this browser suite; existing CPE backend/contract regressions are included in the 364 PHP tests. |
| Go tests/race | **26 top-level tests plus 51 subtests; 0 failed, 0 test cases skipped** | Includes **6 actual PostgreSQL integration tests** within those counts. Parent and child test nodes are reported separately. Two command packages report `[no test files]`; these are package events, not skipped test cases. |
| Payment concurrency | **4 passed, 0 failed, 0 skipped** | Exact manual replay; distinct receipts against one invoice; manual versus fake independently verified VA receipt; two 80-IDR returns against 100 IDR. |
| Network/migration concurrency | **4 passed, 0 failed, 0 skipped** | Same fixed IP, overlapping pools, competing import batches and identical import replay. |
| Session concurrency | **2 passed, 0 failed, 0 skipped** | Session revoke/logout and overlapping independent database-session activity. |
| Populated upgrade and actual restores | **4 passed, 0 failed, 0 skipped** | The four distinct acceptance cases are detailed below. |
| Targeted public-tree secret-pattern review | **56 changed or added files reviewed; 0 findings** | Recorded bounded pattern scan, not a claim about every historical object or every possible secret format. No GitHub Actions were used. |

The four browser suites contain **41 logical cases: 10 + 12 + 8 + 11**, with no failures or skips in the completed run. The M3 compatibility runner preserves the application's real 30-request-per-minute topology limit and uses bounded pacing; it does not disable the limit or programmatically retry 429 responses. Its 11 named cases must not be double-counted as 22.

The payment and network concurrency runners use independent PostgreSQL connections/backend PIDs, observed lock contention, bounded deadlines and fixture-owned cleanup. They exercise real controllers and business permissions; they do not replace HTTP middleware tests or prove live gateway/device behavior. The session runner additionally exercises the actual database session handler and revocation middleware; this is separate from the real-browser session tests. The final rerun after the PHP dependency update passed all **10 scenarios**, with successful cleanup in every runner.

## Finite collector and TimescaleDB evidence

The opt-in periodic benchmark uses normalized synthetic observations, one stream and a restricted telemetry writer. A synthetic sink refuses three polls; this is not a real database outage. The runner then drains the bounded spool, verifies exact replay and checks persisted row counts.

| Measurement | Observed result |
| --- | --- |
| Planned and completed polling | **31 polls × 1,000 synthetic sessions = 31,000 sample rows** |
| Periodic duration | **30.217 seconds** |
| Missing polls, deadline-delay failures and overruns | **0** in this finite run |
| Peak spool | **3 files, 594,654 bytes** |
| Final spool | **0 files / 0 bytes** |
| Exact replay checks | **31** |
| Ingest p95 / p99 | **184.718 ms / 854.222 ms** |
| Quality query after statistics refresh | **915.995 ms after `ANALYZE`** |
| Benchmark-owned database rows after cleanup | **0** |

An earlier quality-query attempt on the newly loaded fixture without refreshed statistics reached the **120-second timeout and failed**. The completed result above follows `ANALYZE`; it is not evidence of acceptable cold-query capacity. The statistics refresh occurs after ingest/replay and does not alter the recorded ingest percentiles. Cleanup was made independent of a failed/canceled query connection and its absence of leftover benchmark rows was verified.

These results establish finite polling, spool recovery, idempotent ingestion and one observed query condition. They do not establish a long-running service-level objective, cold-cache behavior, multi-NAS fan-out capacity, real source latency, production retention cost or a supported subscriber count. Existing source fixture data were preserved.

## Populated migration and actual restore acceptance

| Acceptance case | Result and preserved evidence |
| --- | --- |
| Populated core upgrade, migrations 25 → 28 | **PASS.** All **52 pre-existing application tables** retained matching row fingerprints; **20 were nonempty**. The migration-history table was additional, giving 53 public tables at the 25-migration baseline. Synthetic invoice amount, payment amount and allocated total each remained **67,891 IDR**. Existing anchor **17** remained unchanged and the new `anchor_source` was **NULL**, without invented provenance. |
| Core baseline archive restored into a separate disposable database | **PASS.** Actual restore and reconciliation of the populated baseline, using `--no-owner --no-privileges` under the same existing QA role. This case does not claim original owner/ACL restoration. |
| AAA archive restored into a separate disposable database | **PASS.** **10 tables** restored with a disabled synthetic identity fixture; existing object owners/ACLs and separately copied database grants verified. No live AAA identity or device was enabled. |
| TimescaleDB schema-v3 archive restored into a separate disposable database | **PASS.** Restored **89 polls, 5,096 samples, 27 closed-session evidence rows and 4 `history_runs` rows**, with **1 hypertable and 1 chunk**; existing data, object owners/ACLs and separately copied database grants verified. |

These are **four acceptance cases: one populated upgrade and three actual database restores**. Telemetry source rows were preserved without fixture writes. The initially empty AAA source received only a disabled synthetic fixture; that fixture was removed after restore verification and the original source snapshot was reconciled. No global role changes were made.

The benchmark cleanup and the preserved telemetry fixture are different scopes: zero benchmark leftovers does not mean the telemetry database is empty. These restore rehearsals do not prove offsite backup recovery, WAL/PITR, an RPO/RTO, HA failover or a real-customer cutover.

## Schema, API and rollback

### Additive core migrations

| Migration | Change | Rollback guard |
| --- | --- | --- |
| `2026_12_20_000026_create_identity_session_revocations.php` | Durable session-reference revocation decisions and user index | Refuses to drop recorded decisions. Authorized rollback requires request/session handling that preserves revocation security. |
| `2026_12_20_000027_create_billing_isolation_exceptions.php` | Scoped, versioned isolation exception with actor, reason and optional expiry | Refuses to drop saved exception decisions. |
| `2026_12_20_000028_add_billing_activation_anchor.php` | Checked `billing_policies.anchor_mode`, default `configured`; nullable checked `billing_accounts.anchor_source` | Refuses when an activation-mode policy or activation-derived account exists. Historical accounts retain their integer anchor and unknown provenance. |

Migration 28 does not backfill provenance. Eligible rollback of a configured/customer-override-only state removes the added provenance column; reapplying then leaves that historical source unknown. Existing monetary-history rollback guards also remain in force. Apply additive schema before application code that reads it. A populated production rollback is not a blanket `migrate:rollback` operation: retain records, use a reviewed forward correction or verified compatible restore, and keep feature gates under their existing authorization. Older code cannot safely be assumed to understand recorded revocations, isolation exceptions or activation-mode policies.

### API changes

Four operations are additive:

| Method | Path relative to `/api/v1` | Server permission |
| --- | --- | --- |
| GET | `/organizations/{organization}/subscriptions/{subscription}/isolation-exception` | `billing.read` and `subscriptions.read` |
| PUT | `/organizations/{organization}/subscriptions/{subscription}/isolation-exception` | The read permissions plus `billing.configure`; reason and expected version required |
| GET | `/organizations/{organization}/invoices/export` | `billing.read` |
| GET | `/organizations/{organization}/payments/export` | `payments.read` |

Existing invoice/payment list endpoints gain optional validated filters. Organization billing policy gains optional `anchor_mode`; omission on update preserves the saved mode, while omission on creation uses `configured`. Customer effective policy and subscription preview expose the corresponding mode/resolution metadata. Hold/discount response shapes are restored to their intended existing contracts. No new money-write endpoint or filtered-summary accounting definition is introduced.

The scheduler, network adapters, gateway and provider-reversal resolution retain their existing feature gates. No gate or TLS verification was weakened by this run.

## Earlier failures and their disposition

| Observation | Classification and correction |
| --- | --- |
| Contract capture found hold-release responses containing only `ctid`; discount closure used the same builder pattern | **Application defect.** Fresh scoped response queries and exact first/replay DTO regressions fix both paths; the intended contract was retained. |
| Payment concurrency first attempt failed before lock observation because the request user resolver was reset during binding | **Harness setup defect.** The request is bound before setting its resolver; actual authorization remains enforced. Final four-case concurrency result is separate from that failed attempt. |
| Finance browser stopped at an exact label lookup on a label wrapping a select and its options | **Harness selector defect.** The exact filter form, single native select and direct label text are checked independently. All query, ID/order, download and permission assertions remain. Final result: 12/12. |
| Core browser rerun expected a fresh exception version 0, although an earlier successful run left version 3 | **Harness fixture assumption.** Read baseline V and require exact V+1/V+2/V+3 progression; stale 409 and reader 403 must preserve the complete newer record. Final result: 10/10. |
| Initial frontend check rejected a possibly-null isolation response passed to a required record handler | **Frontend type defect.** Validate the typed response before applying it. Final typecheck/build pass. |
| Initial collector quality query timed out at 120 seconds before refreshed statistics | **Measured performance limit.** Retained explicitly; the 915.995-ms result is after `ANALYZE`, not a cold-query success. |
| Restore assertions initially assumed telemetry writers could read sample rows and an accounting reader connected to AAA | **Harness permission/database assumptions.** Assertions were corrected to the actual role grants and database scope; privileges were not broadened and no application defect was inferred. |

Historical failed attempts are not erased by the final successes, and dependent scenarios that did not run after an earlier failure are not described as independent product failures.

## Reproduction in the isolated QA LXC

Run the following only in the authorized isolated QA environment. Replace placeholders with that environment's existing protected configuration. Do not use production data, addresses, credentials or GitHub Actions. Use a new private artifact directory for each run so captures are not accidentally appended to prior evidence. Raw responses and archives remain outside the checkout.

### Application, concurrency and contract

Provide `APP_KEY` for the synthetic application, the existing socket-only core connection, and the separate synthetic AAA connection. Core is `madn_test`; AAA is `madn_aaa_test`. The PHP tests override their test database settings, but direct concurrency runners also require `APP_ENV=testing`. PostgreSQL must listen only on its private Unix socket for the socket-guarded runners. PHP needs `pcntl`/`posix` for the forked scenarios.

Before the full PHP run, prepare telemetry schema v3, the compiled executable `MADN_NOC_BINARY`, the restricted socket-only `MADN_NOC_DSN`, and the private generated 32-byte base64 `MADN_TELEMETRY_ID_KEY`. Supply the NOC integration DSNs described below. The per-process PHPUnit overrides prevent production-like launcher defaults from shadowing the test configuration; browser and session-concurrency runs retain real database sessions. Application defaults remain disabled outside those explicit synthetic tests.

```bash
set -euo pipefail
export QA_CHECKOUT='<absolute isolated QA checkout>'
export QA_ARTIFACT_DIR='<new absolute private artifact directory outside the checkout>'
export QA_CONTRACT_RUNTIME='<absolute existing private AJV runtime>'
export APP_ENV=testing
export DB_CONNECTION=pgsql
export DB_DATABASE=madn_test
export AAA_DB_DATABASE=madn_aaa_test
umask 077
mkdir -m 0700 "$QA_ARTIFACT_DIR"
cd "$QA_CHECKOUT"
composer install --no-interaction --prefer-dist
php artisan migrate --force
env SESSION_DRIVER=array CACHE_STORE=array MADN_PUBLIC_REGISTRATION=true MADN_NOC_ENABLED=true MADN_CONTRACT_CAPTURE="$QA_ARTIFACT_DIR/responses.ndjson" php vendor/bin/phpunit --colors=never
php vendor/bin/pint --test
npm ci
npm run typecheck
npm run build
timeout --signal=TERM --kill-after=5s 180s php tests/Concurrency/payment_races.php
timeout --signal=TERM --kill-after=5s 180s php tests/Concurrency/network_migration_races.php
timeout --signal=TERM --kill-after=5s 180s php tests/Concurrency/session_revocation_race.php
php artisan route:list --json > "$QA_ARTIFACT_DIR/routes.json"
node tests/Contract/validate.mjs contracts/openapi.yaml "$QA_ARTIFACT_DIR/routes.json" "$QA_ARTIFACT_DIR/responses.ndjson" "$QA_ARTIFACT_DIR/contract-report.json"
composer audit --format=json
npm audit --json
```

The contract runtime supplies AJV 8.17.1 and ajv-formats 3.0.1 outside application dependencies. Contract capture requires a private directory and writes a mode-0600 file. Validate the response capture against the same source and route inventory; do not reuse a successful earlier capture as final-candidate evidence.

### Browser suites

The private launcher starts only the isolated loopback application, provides synthetic fixtures and owns process/database cleanup. Configure `QA_BASE_URL`, `QA_PLAYWRIGHT_MODULE`, `QA_CHROMIUM_EXECUTABLE`, `QA_PHONE`, `QA_PASSWORD`, `QA_ORGANIZATION_ID`, `QA_CUSTOMER_ID`, `QA_LOCATION_ID`, `QA_SERVICE_IDS`, `QA_READER_PHONE` and `QA_READER_PASSWORD`. All identity values are synthetic; keep passwords in the private runtime. Finance may use the separate `QA_FINANCE_READER_PHONE`/`QA_FINANCE_READER_PASSWORD` pair. Its fixture needs at least two invoices with different due/status values and two payments with different method/WIB-date values. The anchor runner changes only the explicitly scoped synthetic policies and uses a hypothetical preview.

```bash
cd "$QA_CHECKOUT"
timeout --signal=TERM --kill-after=5s 210s node tests/Browser/full_completion.mjs
timeout --signal=TERM --kill-after=5s 210s node tests/Browser/finance_filter_export.mjs
timeout --signal=TERM --kill-after=5s 210s node tests/Browser/activation_anchor.mjs
```

The launcher must stop remaining browser/application processes if an external timeout fires. Missing reader fixtures are not a full pass. Existing M3 compatibility fixtures remain separate from these three suites.

### Go/PostgreSQL/TimescaleDB and finite benchmark

Prepare fresh disposable synthetic telemetry and RADIUS fixture databases for each full Go suite invocation according to [collector setup](COLLECTOR.md); apply telemetry migrations 001, 002 and 003 before ingestion. The integration tests require empty initial source tables and intentionally retain fixture rows, so do not run a second full suite against the same fixtures or truncate a preserved database. The finite benchmark has its own cleanup and can follow the populated synthetic suite.

Supply `MADN_TELEMETRY_TEST_DSN`, `MADN_TELEMETRY_TEST_ADMIN_DSN`, `MADN_RADIUS_TEST_DSN`, `MADN_RADIUS_TEST_ADMIN_DSN`, `MADN_NOC_TEST_READER_DSN` and `MADN_NOC_TEST_ADMIN_DSN` through the private runtime. The NOC reader uses the same telemetry schema with its read-only default and grants. The benchmark requires restricted writer/admin connections to the same socket-only `madn_telemetry_test`, with the same absolute Unix socket host/port and distinct roles; no remote or alternate-database fallback applies. Missing integration DSNs can cause skips; those are not equivalent to the reported zero-skip run.

```bash
cd "$QA_CHECKOUT/collector"
go mod verify
go test -race -count=1 -json ./... > "$QA_ARTIFACT_DIR/go-race.jsonl"
go vet ./...
go build ./...
MADN_TELEMETRY_SUSTAINED_QA=1 go test -run '^$' -bench '^BenchmarkSyntheticCollectorPeriodic$' -benchtime=1x -count=1 -timeout=3m ./internal/telemetry
```

The benchmark is an explicit one-shot opt-in and is not silently added to normal test/skip counts. Keep its statistics refresh, elapsed time, spool/replay counts and cleanup result with the private evidence.

### Restore procedure boundary

The populated upgrade fixtures, role inventory, row fingerprints and restore assertions are maintained in the private QA launcher. The public commands below show the archive/restore operations with placeholders; they do not recreate that complete private acceptance harness or authorize adopting an existing database. Use a quiet writer window, matching PostgreSQL/Timescale versions and existing roles, bounded connection/statement/lock timeouts and private archives. Verify each target is absent before creating a new empty disposable database; never overwrite an existing destination.

Core restore intentionally uses `--no-owner --no-privileges` under the existing QA role. AAA and telemetry use the full object archive with owners/ACLs preserved; destination-only database grants are separately copied and compared. These rehearsals do not create or alter global roles. Restores are nonparallel and use `--single-transaction`; Timescale additionally needs its matching extension and pre/post-restore hooks.

```bash
pg_dump --format=custom --dbname="$QA_CORE_SOURCE_DSN" --file="$QA_ARTIFACT_DIR/core-before.dump"
pg_restore --exit-on-error --single-transaction --no-owner --no-privileges --dbname="$QA_CORE_RESTORE_DSN" "$QA_ARTIFACT_DIR/core-before.dump"
pg_dump --format=custom --dbname="$QA_AAA_SOURCE_DSN" --file="$QA_ARTIFACT_DIR/aaa-before.dump"
pg_restore --exit-on-error --single-transaction --dbname="$QA_AAA_RESTORE_DSN" "$QA_ARTIFACT_DIR/aaa-before.dump"
pg_dump --format=custom --dbname="$QA_TELEMETRY_SOURCE_DSN" --file="$QA_ARTIFACT_DIR/telemetry-before.dump"
psql "$QA_TELEMETRY_RESTORE_DSN" -v ON_ERROR_STOP=1 -c 'CREATE EXTENSION IF NOT EXISTS timescaledb'
psql "$QA_TELEMETRY_RESTORE_DSN" -v ON_ERROR_STOP=1 -c 'SELECT timescaledb_pre_restore()'
pg_restore --exit-on-error --single-transaction --dbname="$QA_TELEMETRY_RESTORE_DSN" "$QA_ARTIFACT_DIR/telemetry-before.dump"
psql "$QA_TELEMETRY_RESTORE_DSN" -v ON_ERROR_STOP=1 -c 'SELECT timescaledb_post_restore()'
```

A successful restore command alone is insufficient: compare the expected table fingerprints and money totals, pinned anchor/provenance, AAA disabled state, telemetry schema version/tables/views/counts/hypertable/chunk, applicable owners/object ACLs and the separately copied database grants. Verify Timescale's restoring flag is off after the post-restore hook. Preserve the prior environment until those checks complete. No RPO/RTO, offsite/PITR or live migration acceptance is inferred from this rehearsal.

## Historical live and production boundary

The pre-V2 report did not claim real-provider, live-device, real-funds or real-customer acceptance. Its short benchmark and restore work narrowed specific synthetic evidence gaps without closing capacity, backup/HA or cutover gates. The current V2 section records later implementation, finite-load, migration and staging results while retaining the outstanding provider/device and production approvals explicitly.

Both evidence streams remain attached to their own source snapshots on the cumulative branch. The deployed V2 application SHA is fixed above; a documentation-only publication does not change it.
