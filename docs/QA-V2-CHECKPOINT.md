# Historical V2 implementation checkpoint — superseded 21 December 2026

> This checkpoint records an earlier incomplete QA state and is retained as historical evidence. It is superseded by [the cumulative V2 QA report](QA-FULL-COMPLETION-20261220.md) and [the current completeness status](COMPLETENESS-STATUS-20261221.md). Do not use the old pending/failing checklist below as the current release status.

The V2 implementation extends the cumulative `feat/m3-topology-telemetry` branch from `aefd3899c1df8b0069f15b5012b0b6f8d82f784e`. It remains a draft development candidate. The acceptance ledger is in `FULL-COMPLETION-V2.md`; “implemented” there describes source availability, not a passing final release gate.

## Evidence collected during implementation

All executed builds and tests used an authorized isolated LXC with synthetic data. These results belong to earlier source snapshots in this run. They must not be attributed to the final candidate without a new run, and overlapping suites must not be summed as unique coverage.

| Area | Actual result | Limitation |
| --- | --- | --- |
| Identity/customer | 25 PostgreSQL tests, 389 assertions passed; frontend typecheck passed | Latest portal receipt ownership, managed PPP history and legacy completeness review changes were added afterward |
| Finance focused acceptance | 17 tests, 468 assertions passed | Later targeted postpaid reconciliation and permission checks still require execution |
| Finance recursive recovery | 1 test, 34 assertions passed | Focused evidence only |
| Finance scoped workflows | 2 tests, 73 assertions passed | Focused evidence only |
| Finance existing regression | 111 tests, 2,999 assertions; one failure | An obsolete rejection of approved rolling mode was corrected and passed in a focused rerun; the full 111-test suite was not rerun |
| Callback and portal checkout | 4 tests, 116 assertions passed | Later readiness/configuration changes remain unverified; no live provider test |
| Network release/scope/retention | Release: 3 tests passed; scope: 1 test passed; retention: 1 test passed | Focused snapshots only; newer adapters and authorization rechecks remain pending |
| Retained telemetry | Three PostgreSQL retention tests passed, including retained-v1 upgrade and an actual isolated restore/purge case | Expanded workload, final Go race run and final application integration remain pending |
| Managed network profiles | Last executed run: 1 passed, 2 failed | JSON object key ordering caused the failures; a canonical digest correction was written but not rerun |
| Real browser completion flow | First case passed: owner dashboard with actual synthetic ledger/report/cohort data. Second case failed; remaining nine were not reached | Workspace overlap prevented a theme interaction. Wrapper/CSS fixes were written but not rerun |

The browser attempt recorded no external requests or page exceptions. That observation does not establish that the unexecuted flows work. The new five-case finance browser suite and the expanded payment concurrency case are authored but unexecuted.

## Changes after the last successful focused runs

These include final permission rechecks under the organization lock, migration 39 circuit/IPv6 support, migration 40 targeted postpaid compensation, portal historical receipt and managed PPP ownership rules, legacy completeness review, the merged OpenAPI surface, latest UI states, and the two corrections identified above. The final source has not completed formatting, typecheck/build, integrated feature tests, captured-response contract validation, concurrency, browser acceptance or Go race/load testing.

Authorized QA execution became unavailable during the run. Development source was preserved on the existing branch; no host builds, host tests or GitHub Actions were substituted.

## Resume at the final candidate

1. Synchronize the frozen candidate to the existing isolated QA workspace and verify its source manifest. Apply migrations 39 and 40 and the matching isolated AAA additions; preserve existing synthetic evidence.
2. Run formatting and frontend typecheck/build, then the new focused identity, legacy, billing, network profile, circuit and IPv6 suites. Resolve failures before collecting final integration evidence.
3. Run the full PostgreSQL suite with response capture, OpenAPI/route validation, the payment and provisioning concurrency runners, both new real browser suites, and the existing compatibility suites.
4. Run collector unit/integration/race checks, retained-data upgrade/rollup/restore acceptance and the expanded bounded load workload. Record resource, latency, loss and recovery measurements.
5. Complete dependency review and current-source security review. Obtain separate actual device/provider evidence where required; safe sandbox credentials and independent device approval remain external gates.
6. Perform fresh core/AAA/application backups and actual restores, the populated migration/rollback rehearsal and private legacy-copy rehearsal. Only then promote the exact passing candidate to staging and run health/smoke checks.

`RELEASE-CANDIDATE-V2.md` defines the migration map, recovery approach and proposed pilot. Preparing that procedure is not an executed restore, a staging deployment or authorization for production cutover.
