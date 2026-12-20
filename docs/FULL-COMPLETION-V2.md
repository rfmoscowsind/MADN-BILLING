# Full completion V2 acceptance ledger

Scope: M0–M3.1 and the approved admin/customer presentation, preserving M3.2/M3.3 interfaces. This ledger tracks requirements, not the number of existing passing tests. Production cutover, real payments and customer network changes require a separate final approval.

## Status vocabulary

- **CODE COMPLETE**: implemented end to end, including persistence, permissions, contract and reachable UI where appropriate.
- **QA VERIFIED**: the exact candidate passes the stated isolated functional acceptance.
- **LIVE VERIFIED**: an authorized real provider/device/source test supplies evidence for that criterion.
- **DEPLOYED**: the exact candidate is installed and checked in the named environment.

No status implies another. A pending provider/device gate does not stop independent development.

## Acceptance checklist

Initial V2 state: existing implementation is retained. Items below require either new implementation or final candidate verification; a historical test is not a new completion claim.

| ID | Requirement and observable acceptance | Implementation owner | V2 evidence |
| --- | --- | --- | --- |
| M0-01 | Reproducible locked dependencies, PostgreSQL migrations, minimal health and private runtime | Integration | Pending final candidate |
| M0-02 | Phone identity, optional/enforced MFA, replay protection, session inventory/revocation and login limits | Identity | Existing; final regression pending |
| M0-03 | Authorized all-factors-lost recovery, identity-proof reference, revocation and audit; offline owner recovery | Identity | Implemented; recovery and identity focused suites passed; final candidate pending |
| M0-04 | Custom granular roles; delegated grant cannot exceed actor permissions or scope; owner protected | Identity | Implemented; identity focused suites passed; final candidate pending |
| M0-05 | Organization plus area/POP/NAS/assignment/self scope on object and list boundaries | Identity/integration | Implemented across identity, finance and network; focused identity/finance evidence; final regression pending |
| M0-06 | Explicit verified portal/customer binding; phone coincidence cannot claim existing services | Identity | Implemented; focused portal binding tests passed; latest receipt/managed-usage integration pending |
| M0-07 | Contact assistance remains reviewed; public registration and external delivery retain explicit gates | Identity | Final regression pending |
| M11-01 | Multiple accounts/locations/services, pinned product revision and scoped CRUD | Identity | Existing; final regression pending |
| M11-02 | Quote, separate approval permission, payment-before/free/postpaid installation, idempotent identity intent | Identity | Existing; final regression pending |
| M11-03 | Postapproval cancellation before activation with full/partial/no manual refund and immutable evidence | Identity/finance | Implemented; focused lifecycle evidence; final candidate pending |
| M11-04 | Approved termination preserves debt/account/history; ONT return recorded; address release waits for verified deprovision | Identity/network | Implemented; lifecycle/release focused evidence; latest adapters pending |
| M11-05 | Confirmed installation and actual network activation remain distinct from payment and desired policy | Network | Final candidate and device gate |
| M12-01 | Prepaid/postpaid, H-7, WIB grace, month-end/leap-year anchor and deterministic integer rounding | Finance | Existing; final regression pending |
| M12-02 | Global/product/customer policy precedence; pinned fixed/prorata default, fixed/free and rolling resume | Finance | Implemented; focused finance evidence; final candidate pending |
| M12-03 | Cuti/financial isolation stop recurring charges; arrears-only unlock; independent holds persist | Finance | Final regression pending |
| M12-04 | Upgrade pay-first/next-bill/next-period, downgrade next-period; pinned quote and verified network application | Finance/network | Implemented; focused finance evidence; actual network acceptance still required |
| M12-05 | Manual compensation nominal/percent/free days, bounded mass target selection, dedup, immutable adjustments | Finance | Implemented; focused finance evidence; postpaid-target extension pending QA |
| M12-06 | Optional automatic compensation requires explicit thresholds and verified impact; missing telemetry is not an outage | Finance | Implemented with explicit verified-rule policy; no automatic live detection asserted |
| M12-07 | Default nonpayable postpaid estimate; explicit early collection reconciles holds/compensation without rewriting invoices | Finance | Implemented including targeted invoice reconciliation and one-time grant consumption; migration40 QA pending |
| M12-08 | Scheduler/outbox replay and concurrent issuance produce one immutable invoice per eligible period | Finance | Final concurrency pending |
| M13-01 | Whole-invoice combined checkout; verified manual cash/transfer; exact allocations and no wallet | Finance | Existing; final regression pending |
| M13-02 | TriPay raw-body signature, provider reconciliation, duplicate/failed/late callback and mismatch handling | Integration/finance | Synthetic final pending; sandbox secret gate |
| M13-03 | Manual refund and reversal review, immutable corrections, bounded amounts and no automatic funds movement | Finance | Implemented; focused manual correction/recursive attribution evidence; new race pending |
| M13-04 | Receipts/principal/fees/refunds/outstanding reconcile; due-soon/grace/isolation/collection cohorts and area drilldown | Finance | Implemented; focused report/cohort evidence and real browser overview passed |
| M13-05 | Bounded CSV exports and date/method filters enforce the same permission and object scopes | Finance/integration | Final regression pending |
| M13-06 | Exact callback-only HTTPS ingress preserves private administration and existing route ownership | Integration | Exact stateless public handler implemented and focused test passed; ingress not deployed |
| M21-01 | NAS/routing-domain inventory, capability checks, per-NAS versioned profile mappings | Network | Final regression pending |
| M21-02 | Explicit managed profile creation/adoption with preview, ownership and safe readback | Network | Implemented create/adopt/reconcile preview, ownership and readback; final focused QA pending |
| M21-03 | Single allocator; IPv4/IPv6 exclusions, fixed/dynamic conflict checks and concurrent uniqueness | Network | Final concurrency pending |
| M21-04 | Reservation survives reconnect/cuti/isolation; release only after confirmed termination/deprovision | Network | Implemented verified release and active reservation reuse; final adapter QA pending |
| M22-01 | Durable versioned outbox; desired/applied/observed separation; partial failure/retry/stale-job protection | Network | Final regression pending |
| M22-02 | Scoped local/AAA projections, single authority, exact readback and managed-object guards | Network | Final regression pending |
| M22-03 | PPPoE fixed/dynamic, local precedence, explicit Reject versus unavailable, active restriction and narrow walled garden | Network | Independent CHR approval and lab evidence required |
| M22-04 | IPoE/static/IPv6 adapters require explicit capabilities and trusted ingress; unsupported execution fails closed | Network | Dedicated local circuit and RADIUS IPv6-PD adapters implemented; capability gates retained; focused/live QA pending |
| M23-01 | Immutable source keys/snapshot/digest, explicit mapping and counts/balance reconciliation | Network | Existing; final regression pending |
| M23-02 | Bounded dry-run/commit/replay, no silent merge/adoption, fresh corroborated binding and conflict checks | Network | Final concurrency pending |
| M23-03 | Authorized read-only legacy mapping plus isolated rehearsal preserves source and suppresses all side effects | Integration/network | Read-only aggregate preflight performed; completeness-review UI/API/CLI implemented; private-copy rehearsal pending |
| M31-01 | Read-only collector, bounded polling/deadline/backoff/jitter and recoverable bounded spool | Network | Final Go/race pending |
| M31-02 | Dedup/session epochs, source ownership, counter resets/gaps/overflow/Gigawords and quality semantics | Network | Final Go/PG and device evidence pending |
| M31-03 | Retained v1 upgrade preserves data and metadata with reconciliation and recoverable failure | Network | Implemented; focused PostgreSQL retained-data evidence recorded; final candidate pending |
| M31-04 | Standard/Hemat/Extended retention and minute/hour/day aggregation; purge requires coverage/capacity/backup validation | Network | Implemented; focused PostgreSQL retention and actual restore evidence recorded; expanded workload pending |
| M31-05 | Sustained finite load and real sink outage recovery measured with latency/resource/missingness evidence | Network/integration | Final workload pending |
| UI-01 | Approved compact admin navigation, actual data, responsive desktop/mobile and persistent dark mode | Integration | Implemented; earlier typecheck passed; real browser found wrapper overlap, source fix written, retest pending |
| UI-02 | Bound customer portal: services/invoices/payment history/available real usage, self scope and no mock controls | Integration/identity | Implemented; focused checkout/binding tests passed; new real browser portal cases pending |
| UI-03 | New workflows reachable with loading/empty/error/forbidden states; old supported workflows retained | Integration | New workflow panels integrated; final typecheck/browser regression pending |
| QA-01 | Integrated PostgreSQL, concurrency, OpenAPI responses, browser, Go race and dependency checks on final candidate | Integration | Pending implementation completion |
| QA-02 | Actual core/AAA/telemetry backup and restore; populated upgrade and rollback rehearsal | Integration | Pending final candidate |
| STG-01 | Backup, reviewed migrations, exact application/binary, private HTTPS health and smoke, verified rollback | Integration | Gate pending |
| REL-01 | Release candidate, migration/cutover rehearsal and concrete pilot plan for final production approval | Integration | Release/migration/cutover/pilot procedure prepared; candidate gates and owner production approval pending |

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
