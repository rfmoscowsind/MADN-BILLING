# Full completion V2 acceptance ledger

Scope: M0–M3.1 and the approved admin/customer presentation, preserving M3.2/M3.3 interfaces. This ledger tracks requirements, not the number of existing passing tests. Production cutover, real payments and customer network changes require a separate final approval.

## Status vocabulary

- **CODE COMPLETE**: implemented end to end, including persistence, permissions, contract and reachable UI where appropriate.
- **QA VERIFIED**: the exact candidate passes the stated isolated functional acceptance.
- **LIVE VERIFIED**: an authorized real provider/device/source test supplies evidence for that criterion.
- **DEPLOYED**: the exact candidate is installed and checked in the named environment.

No status implies another. A pending provider/device gate does not stop independent development.

## As-built staging status — refreshed 21 December 2026

The active staging **application source is `e6d621cbcc721a9ddecea82287c597c2d8d9b463`**. This is a one-file application fix to `app/Domain/Billing/TriPay.php` that sends the Tripay create-transaction payload as JSON; the sandbox previously rejected the form-encoded nested `order_items`. The NOC/collector binary remains from `a57079abf6bb7f2ac59d050a3a987eb74aa49f8a`; its source was not changed by e6. The current PR branch head is a later documentation-only snapshot and is not the installed application SHA.

The previously pending finite telemetry gate, core upgrade/rollback rehearsal, actual core/AAA upgrades, staging health/browser checks and callback routing rehearsal have completed. The unchanged 181-poll × 5,000-session synthetic workload persisted 905,000 samples, verified 181 committed replays and ended with zero missing rows or spool files; ingest p95 was 527.520 ms. Its durability settings and deadlines were retained. This finite result is not a claim of capacity for 5,000 production subscribers.

Actual core migrations advanced 25 → 42 while preserving all original 53 tables' values, identities, owner/RBAC and grants; 72 tables now include 19 new empty tables. AAA advanced 10 → 12 tables with the original data/ACLs preserved and its authentication daemon inactive. Private staging passed eight real browser cases. The enabled application FPM NOC reader returned truthful missing/unknown state in 34.507 ms without configuration overrides or fabricated observations. Callback activation and reapply each passed 19 HTTP checks; actual rollback passed five checks and restored the old callback-path 404. The public root and noncallback API route remained unchanged.

**LIVE VERIFIED remains scoped:** deployed runtime/authentication/read paths and callback HTTP controls are observed. TriPay is enabled in sandbox mode only (BRIVA); real sandbox create/detail/callback/replay and fail-closed reversal cases have passed with synthetic invoices. The current audit confirmed GET 405 and a synthetic invalid-signature POST 403 with no session cookie. Credential rotation is not independently verified and is required before production use. CHR active-session cross-source, PPPoE/RADIUS/AAA beyond the bounded synthetic lab, IPoE/IPv6, CPE/OLT, and production device behavior remain separate gates. Production pilot/cutover still requires final owner approval. Detailed results and preserved failures are summarized in [the as-built QA record](QA-FULL-COMPLETION-20261220.md#v2-as-built-verification) and [the release record](RELEASE-CANDIDATE-V2.md#as-built-staging-release).

## Acceptance checklist

Evidence refreshed on 20 December 2026 for the canonical combined candidate. QA means the explicitly named isolated acceptance; provider/device verification and deployment are tracked separately. Historical evidence is not substituted for a current gate.

| ID | Requirement and observable acceptance | Implementation owner | V2 evidence |
| --- | --- | --- | --- |
| M0-01 | Reproducible locked dependencies, PostgreSQL migrations, minimal health and private runtime | Integration | QA VERIFIED / DEPLOYED: locked artifact, actual core 25 → 42 upgrade with preservation, private HTTPS health and eight staging browser cases verified. |
| M0-02 | Phone identity, optional/enforced MFA, replay protection, session inventory/revocation and login limits | Identity | QA VERIFIED: final 477-test PostgreSQL suite and actual browser session/revocation cases. |
| M0-03 | Authorized all-factors-lost recovery, identity-proof reference, revocation and audit; offline owner recovery | Identity | QA VERIFIED: final recovery/identity cases; offline owner recovery remains separately controlled. |
| M0-04 | Custom granular roles; delegated grant cannot exceed actor permissions or scope; owner protected | Identity | QA VERIFIED: final granular delegation cases and actual custom-role browser save with navigation protection. |
| M0-05 | Organization plus area/POP/NAS/assignment/self scope on object and list boundaries | Identity/integration | QA VERIFIED: final permission/object-scope cases across identity, finance and network; contract responses validated. |
| M0-06 | Explicit verified portal/customer binding; phone coincidence cannot claim existing services | Identity | QA VERIFIED: explicit binding, scoped receipt/checkout and actual retained-usage browser with session revocation. |
| M0-07 | Contact assistance remains reviewed; public registration and external delivery retain explicit gates | Identity | QA VERIFIED: final contact-assistance and registration-gate cases; external delivery remains gated. |
| M11-01 | Multiple accounts/locations/services, pinned product revision and scoped CRUD | Identity | QA VERIFIED: final CRUD and pinned-revision cases; catalog changes preserve existing subscription terms. |
| M11-02 | Quote, separate approval permission, payment-before/free/postpaid installation, idempotent identity intent | Identity | QA VERIFIED: final installation, approval, payment and identity-intent cases. |
| M11-03 | Postapproval cancellation before activation with full/partial/no manual refund and immutable evidence | Identity/finance | QA VERIFIED: final paid cancellation, reviewed refund and immutable-history cases. |
| M11-04 | Approved termination preserves debt/account/history; ONT return recorded; address release waits for verified deprovision | Identity/network | QA VERIFIED: final termination/earned-charge/ONT/release cases. Actual device deprovision remains a live gate. |
| M11-05 | Confirmed installation and actual network activation remain distinct from payment and desired policy | Network | QA VERIFIED: final desired/applied/activation boundary cases. Actual device acceptance remains gated. |
| M12-01 | Prepaid/postpaid, H-7, WIB grace, month-end/leap-year anchor and deterministic integer rounding | Finance | QA VERIFIED: final billing calendar/rounding cases and eight actual browser anchor cases. |
| M12-02 | Global/product/customer policy precedence; pinned fixed/prorata default, fixed/free and rolling resume | Finance | QA VERIFIED: final policy-precedence and resume cases; anchor policy/browser compatibility verified. |
| M12-03 | Cuti/financial isolation stop recurring charges; arrears-only unlock; independent holds persist | Finance | QA VERIFIED: arrears-only payment, independent holds, pause and reviewed-settlement cases in the final suite. |
| M12-04 | Upgrade pay-first/next-bill/next-period, downgrade next-period; pinned quote and verified network application | Finance/network | QA VERIFIED: final pay-first/deferred/next-period and paid rollback cases; actual network application remains gated. |
| M12-05 | Manual compensation nominal/percent/free days, bounded mass target selection, dedup, immutable adjustments | Finance | QA VERIFIED: final compensation, one-time grants and issued-postpaid targeting; actual bulk-preview browser save verified. |
| M12-06 | Optional automatic compensation requires explicit thresholds and verified impact; missing telemetry is not an outage | Finance | QA VERIFIED: explicit verified-impact rule policy; automatic live impact detection is not asserted. |
| M12-07 | Default nonpayable postpaid estimate; explicit early collection reconciles holds/compensation without rewriting invoices | Finance | QA VERIFIED: migration 40 and final estimate/early-collection/reconciliation cases preserve issued invoices. |
| M12-08 | Scheduler/outbox replay and concurrent issuance produce one immutable invoice per eligible period | Finance | QA VERIFIED: real competing scheduler processes produce exactly one invoice/cycle and one discount consumption. |
| M13-01 | Whole-invoice combined checkout; verified manual cash/transfer; exact allocations and no wallet | Finance | QA VERIFIED: final receipt/checkout cases and real payment-ledger concurrency; no wallet or partial-payment feature. |
| M13-02 | TriPay raw-body signature, provider reconciliation, duplicate/failed/late callback and mismatch handling | Integration/finance | QA VERIFIED / sandbox LIVE VERIFIED: BRIVA create/detail, signed callback, replay idempotency, invalid signature/event/status, reference and amount mismatch, FAILED/EXPIRED, reversal fail-closed, and ledger reconciliation. Production merchant and credential-rotation acceptance remain open. |
| M13-03 | Manual refund and reversal review, immutable corrections, bounded amounts and no automatic funds movement | Finance | QA VERIFIED: final manual correction/reversal and shared-cap concurrency cases; no automatic money movement. |
| M13-04 | Receipts/principal/fees/refunds/outstanding reconcile; due-soon/grace/isolation/collection cohorts and area drilldown | Finance | QA VERIFIED: final scoped reports/cohorts and actual browser overview; five financial workflow browser cases also verified. |
| M13-05 | Bounded CSV exports and date/method filters enforce the same permission and object scopes | Finance/integration | QA VERIFIED: twelve real browser filter/export cases and final API scope cases. |
| M13-06 | Exact callback-only HTTPS ingress preserves private administration and existing route ownership | Integration | DEPLOYED / HTTP LIVE VERIFIED: activation 19 checks, actual rollback 5 checks plus old-path 404, reapply 19 checks; existing routes unchanged. Current sandbox ingress rejects GET (405) and synthetic invalid-signature POST (403); no session cookie is issued. No real-money payment is implied. |
| M21-01 | NAS/routing-domain inventory, capability checks, per-NAS versioned profile mappings | Network | QA VERIFIED: final NAS/domain/capability and inventory cases; actual discovery requires configured scoped targets. |
| M21-02 | Explicit managed profile creation/adoption with preview, ownership and safe readback | Network | QA VERIFIED: final managed profile create/adopt/reconcile, ownership and readback cases. |
| M21-03 | Single allocator; IPv4/IPv6 exclusions, fixed/dynamic conflict checks and concurrent uniqueness | Network | QA VERIFIED: final IPv4/IPv6 cases plus actual fixed-IP and overlapping-pool process races. |
| M21-04 | Reservation survives reconnect/cuti/isolation; release only after confirmed termination/deprovision | Network | QA VERIFIED: confirmed-release, reservation reuse and stale/version/ownership adapter cases. |
| M22-01 | Durable versioned outbox; desired/applied/observed separation; partial failure/retry/stale-job protection | Network | QA VERIFIED: final durable-outbox/version/retry/partial-failure cases. |
| M22-02 | Scoped local/AAA projections, single authority, exact readback and managed-object guards | Network | QA VERIFIED / schema DEPLOYED: final projection/readback and isolated upgrade/rollback cases; actual AAA 10 → 12 upgrade preserved old data/ACLs. Daemon remains inactive; live authentication is gated. |
| M22-03 | PPPoE fixed/dynamic, local precedence, explicit Reject versus unavailable, active restriction and narrow walled garden | Network | Fixture acceptance verified; independent CHR approval and actual PPPoE/RADIUS/restriction evidence remain a LIVE VERIFIED gate. |
| M22-04 | IPoE/static/IPv6 adapters require explicit capabilities and trusted ingress; unsupported execution fails closed | Network | QA VERIFIED: final circuit/IPv6 capability, trusted-ingress and readback cases. Real IPoE/static/IPv6 device acceptance remains gated. |
| M23-01 | Immutable source keys/snapshot/digest, explicit mapping and counts/balance reconciliation | Network | QA VERIFIED: final immutable-source/digest/mapping cases and canonical legacy rehearsal. |
| M23-02 | Bounded dry-run/commit/replay, no silent merge/adoption, fresh corroborated binding and conflict checks | Network | QA VERIFIED: actual competing-batch/replay races and canonical populated restore/replay. |
| M23-03 | Authorized read-only legacy mapping plus isolated rehearsal preserves source and suppresses all side effects | Integration/network | QA VERIFIED: read-only source snapshot and isolated legacy-source rehearsal with two actual restores and no operational side effects; commercial review still required. |
| M31-01 | Read-only collector, bounded polling/deadline/backoff/jitter and recoverable bounded spool | Network | QA VERIFIED: final 32-test Go race suite and unchanged 181 × 5,000 finite workload with bounded backlog, exact replay and empty final spool. |
| M31-02 | Dedup/session epochs, source ownership, counter resets/gaps/overflow/Gigawords and quality semantics | Network | QA VERIFIED: final source/ownership/counter/history cases; live CHR accounting remains separately gated. |
| M31-03 | Retained v1 upgrade preserves data and metadata with reconciliation and recoverable failure | Network | QA VERIFIED: actual retained-v1 upgrade and failure-recovery cases in the final Go/PostgreSQL suite. |
| M31-04 | Standard/Hemat/Extended retention and minute/hour/day aggregation; purge requires coverage/capacity/backup validation | Network | QA VERIFIED: final retention/aggregation/restore cases, 61,000-sample bounded load, staging actual restore and completed representative finite workload. Production retention capacity remains separately measured. |
| M31-05 | Sustained finite load and real sink outage recovery measured with latency/resource/missingness evidence | Network/integration | QA VERIFIED: 181 polls, 905,000 samples, 181 replays, zero missing rows/final spool; ingest p95 527.520 ms. Current collector actual server-outage recovery also passed. Prior failures retained; no production subscriber-capacity claim. |
| UI-01 | Approved compact admin navigation, actual data, responsive desktop/mobile and persistent dark mode | Integration | QA VERIFIED: actual responsive desktop/mobile administration, compact navigation, real scoped data and persistent dark mode. |
| UI-02 | Bound customer portal: services/invoices/payment history/available real usage, self scope and no mock controls | Integration/identity | QA VERIFIED: actual services/invoices/receipts and eight Go/Timescale retained-usage browser cases, including ownership and session revocation. |
| UI-03 | New workflows reachable with loading/empty/error/forbidden states; old supported workflows retained | Integration | Final typecheck/build verified; 54 actual browser cases passed, including all five financial workflow cases. |
| QA-01 | Integrated PostgreSQL, concurrency, OpenAPI responses, browser, Go race and dependency checks on final candidate | Integration | QA VERIFIED: PHP 477/11,341, four concurrency suites, OpenAPI 4,853 responses/172 operations/52 V2 successes, Go race 32, isolated browser 54, dependency audits and final finite load. Eight staging browser cases are additional deployed-runtime evidence. |
| QA-02 | Actual core/AAA/telemetry backup and restore; populated upgrade and rollback rehearsal | Integration | QA VERIFIED: actual application/core/AAA/telemetry restores and core/AAA candidate upgrade/rollback rehearsals. Fresh backups were actually restored before staging upgrades; post-upgrade data/ACL preservation passed. |
| STG-01 | Backup, reviewed migrations, exact application/binary, private HTTPS health and smoke, verified rollback | Integration | DEPLOYED: application e6d621c with the matching unchanged a57079a NOC/collector binary, actual core/AAA upgrades, private HTTPS health, eight browser cases, enabled FPM NOC TLS reader and scoped callback rollback/reapply verified. Billing scheduler, public registration, discovery, provisioning, CPE and reversal resolution remain disabled; TriPay is sandbox-only. |
| REL-01 | Release candidate, migration/cutover rehearsal and concrete pilot plan for final production approval | Integration | Artifact and staging deployment verified; migration/restore/rollback rehearsals and concrete pilot procedure recorded. Provider/device LIVE VERIFIED and final production pilot/cutover approval remain open. |

## Approved business choices incorporated in V2

1. Reviewed admin recovery with session revocation and audit; owner recovery is offline.
2. Custom roles and granular scoped delegation, default deny.
3. Paid installation cancellation may approve a full, partial or zero manual refund according to reviewed actual costs.
4. Termination requires approval and verified deprovision before address release; debt and history remain.
5. Fixed/prorata is the default resume policy; fixed/free and rolling are configurable with deterministic precedence.
6. Upgrade pay-first is default; next-bill and next-period are configurable. Downgrade takes effect next period.
7. Compensation is manual by default; automatic mode requires explicit verified impact and thresholds.
8. Postpaid H-7 is an estimate by default; product-specific early collection uses separate audited reconciliation.
9. Refund/reversal is manual by default; ambiguous provider evidence remains reviewed. No invented refund API or real transfer.
10. Standard retention: raw 30 days, minute 90 days, hour 12 months, day 2 years. Hemat: 7/30 days, 6 months/1 year. Extended: 90/180 days, 24 months/5 years. Financial/audit history is separate.
11. Routine implementation, architecture, dependencies and non-force development publication are autonomous within scope.
12. Owned isolated lab resources and bounded tests are authorized; backup/restore precedes removal. Independent device approval remains required.
13. TriPay sandbox only; absence of safely configured secrets does not block independent work.
14. Legacy source is read-only; rehearsal uses a private isolated copy without operational side effects.
15. Staging is authorized after quality and backup/rollback gates; administration stays private.
16. Approved admin/customer design integration is in scope; later roadmap features are not implied.
17. Production release/pilot preparation is authorized; actual production action requires a separate final approval.
18. Finish independent missing features before cumulative regression, maintain the four statuses and precise continuation evidence.

All builds/tests run in the authorized isolated LXC. No GitHub Actions. Credentials, customer data, private inventories and raw evidence stay outside this public repository.
