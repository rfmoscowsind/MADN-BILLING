# Billing and finance completion V2

This document records the M1.2/M1.3 implementation added during the 2026-12-20 completion run. It supplements `RECURRING-BILLING.md`, `BILLING-PAYMENTS.md`, and the OpenAPI contract. The owner-approved rules replace the earlier global fixed-resumption restriction and the earlier UI freeze. Source availability, synthetic QA, live verification, and deployment are separate states.

## Commercial terms and plan changes

Resumption and postpaid issuance follow customer override, then pinned product revision, then organization defaults. Nullable product values inherit the organization policy; a product revision can explicitly choose fixed or rolling resumption and earned or lead postpaid issuance. Enrollment pins the effective choices. Changing catalog defaults does not rewrite an existing account or an issued cycle. Catalog access types retain PPPoE, IPoE, and static support.

`PlanChangeController` provides compatible mapping options, a server-calculated preview, history, creation, and cancellation. A quote pins the current service, target product revision, mapping, price difference, billing period, and network intent version. Creation requires the previewed amount and intent version. Reusing a request ID with changed commercial inputs conflicts.

| Change | Commercial and network behavior |
| --- | --- |
| Upgrade, pay first | Issue a separate plan-change invoice. Dispatch waits for verified settlement. The stored product revision changes only after provisioning verifies the new mapping and a fresh session. |
| Upgrade, next bill | Queue the authorized change; issue the measured difference after verified application, with the existing period end as the collection boundary. |
| Downgrade or next period | Wait for the period boundary. Prevent advance issuance of the old base price while the change is unresolved. |
| Delayed paid upgrade | Expose the calculated refund due. Actual returned funds use the explicit manual correction workflow; no transfer is invented. |
| Application across the quoted period boundary | Enter review-required state. Do not silently apply the old quote to another period. |
| Cancel an undispatched change | Require an unpaid, unambiguous change without an active checkout. Preserve the original invoice and record a credit and cancellation reason. |

The scheduler and hold reconciliation exclude cancelled, terminating, and terminated services from new billing or reactivation. Existing recurring and legacy opening debt remains collectible. A cancelled installation's explicitly retained installation cost remains collectible without reopening the order or enabling service.

Plan-change reads require `billing.read`, `subscriptions.read`, `catalog.read`, and `network.read`, plus service scope. Creation adds `subscriptions.manage`, `billing.issue`, and `network.provision`; cancellation adds `subscriptions.manage` and `billing.adjust`. The write endpoints recheck current permissions and scope while holding the same organization lock used for role and scope changes.

## Outage compensation

Compensation supports nominal IDR, percentage in basis points, and free days. Operators can select explicit services, one customer, one area, or services assigned to a current PON/ODP topology revision. A batch is bounded to 1,000 services. Preview returns the exact service IDs and a target hash; creation recomputes the selection under the organization lock and requires the same identities, even if the count did not change.

The default source is manual approval of a verified impact. The optional automatic rule requires explicit enablement, minimum outage duration, matching kind and value, and a verified detection reference. Missing telemetry is never accepted as proof of an outage. Each incident can compensate a service only once. Grant history records the approver, evidence reference, calculation kind, and actual consumed amount.

There are two explicit applications:

1. **Next eligible cycle:** a grant reduces the next eligible issued cycle after the configured start date, after the normal discount. The reduction is capped to the remaining cycle amount and cannot create a wallet or cash balance.
2. **Postpaid reconciliation:** preview selects exactly one already issued `postpaid_lead` recurring invoice per service containing the affected service date. The batch pins those invoice IDs and creates review items. The approval date is today in WIB; the affected service date may be historical. A grant does not change the invoice at creation.

The postpaid review recomputes the original immutable calculation with actual closed pauses, the saved cutoff, prior compensation, and pending targeted grants. An unpaid invoice receives a formal credit; a paid invoice requires an actual refund reference, returned date, and shared return-cap checks. Resolution consumes each targeted grant once, including a zero applied amount when another grant already exhausted the eligible amount. Targeted grants never spill into a later cycle. Repeated incidents add only the newly approved reduction. Existing invoice amount, payment receipt, allocation, and original cycle snapshot remain unchanged.

Compensation reads and preview require `billing.read` and `subscriptions.read`; creation adds `billing.discounts`. A restricted operator sees a historical batch only if every grant is in scope. Global automatic-policy changes require `billing.configure`, `billing.read`, and organization-wide scope. Creation, replay, and policy writes recheck current authority under the organization lock.

## Manual payment corrections and shared caps

`GET/POST /organizations/{organization}/payments/{payment}/corrections` exposes the original receipt, its actual allocations, remaining return capacity, and append-only correction history. A restricted operator must be allowed to view every allocation in the receipt; mixed-scope or unallocated receipts are not exposed to restricted staff.

An approved correction records actual externally verified funds as either a refund or a reversal. Principal, unallocated principal, and returned gateway fees are separate integer-IDR amounts. The total receipt cap and individual invoice caps include ordinary invoice refunds, unallocated refunds, installation cancellation refunds, provider reversal records, and prior manual corrections. An evidence reference cannot be reused across those streams. Exact retries return the existing correction; changed retries conflict.

A refund records the returned money without reopening settled debt. A reversal creates a separate `manual_recovery` invoice for each affected allocation. The original invoice remains paid, and its payment and allocation are preserved. Recovery collection is explicit; a correction performs neither a provider transfer nor an automatic network change. Recovery invoices are excluded from new-revenue totals and from the original billed denominator. The TriPay workflow does not create a replacement gateway checkout for these manual recovery invoices.

Correction creation requires `billing.read`, `billing.adjust`, `payments.read`, `payments.verify`, and `payments.refund`. The controller rechecks these permissions inside the organization lock; the domain rechecks whole-receipt scope before replay or insertion. PostgreSQL triggers reject updates and deletes on correction headers and items.

The unallocated exception list reports `correction_returned_idr` separately from legacy refunds and subtracts both from `remaining_idr`. The UI opens the receipt's correction panel from that list, so a completed generic correction is not presented as still available for return.

## Reports and scoped workflows

`GET /organizations/{organization}/finance/report` accepts an inclusive WIB date range of at most 366 days, an optional area and payment method, and a bounded due-soon window. It returns actual receipts, returns, billed obligations, collection ratio, outstanding debt, daily series, method breakdown, area breakdown, and due cohorts. The cohort endpoint supports `due_today`, `due_soon`, `grace`, `overdue`, and `isolation` drilldowns.

Collection ratios use invoices due in the selected period. Receipt and return trends use their actual WIB event dates. Recovery payments are attributed recursively to the original obligation; a second reversal or refund of a recovery receipt neither creates new revenue nor falsely reports the original debt as fully collected. Restricted and area-filtered receipt aggregates include only fully visible receipts. The historical all-time organization summary remains organization-wide rather than silently changing its meaning for a restricted operator.

Existing invoice/payment lists and exports, service holds, discounts, invoice review, customer billing overrides, and isolation exceptions enforce service/customer scope. Updating a customer-wide billing override requires visibility of all that customer's locations and services. Its DTO exposes `can_configure`, and the UI respects that permission. Global billing policy and unallocated-return administration remain organization-wide actions.

## Schema and rollback

| Migration | Purpose |
| --- | --- |
| `000032_create_subscription_plan_changes` | Product billing overrides, approved global rolling option, plan-change history and invoice types. |
| `000033_create_billing_compensation` | Explicit compensation policy, batches, grants, and incident deduplication. |
| `000034_create_manual_payment_corrections` | Correction headers/items and database immutability triggers. |
| `000035_index_finance_and_plan_history` | Report/history indexes and plan cancellation reason. |
| `000040_target_compensation_invoice_reviews` | Explicit grant-to-invoice targeting and zero-consumption history when reconciliation reaches the cap. |

Migration 33 uses a 24-character source column so `verified_automatic` fits. A fresh migration gate must verify the final source; an earlier isolated QA copy was corrected during implementation. Migration 40 was not yet applied at this checkpoint. Migrations refuse destructive rollback when related financial or compensation history exists. Deployment must use a forward repair or a verified pre-deployment database restore in that case; deleting financial history is not a rollback strategy.

## Recorded QA evidence and remaining gates

All commands below ran in the isolated QA runtime against synthetic PostgreSQL. They describe earlier source snapshots during this run, not the final development candidate.

| Evidence label | Actual result |
| --- | --- |
| `finance-v2-focused-4` | 17 tests, 468 assertions passed. Covered commercial policy inheritance, plan-change gates, compensation, manual correction caps, scope boundaries, and reporting. |
| `finance-v2-chain` | 1 test, 34 assertions passed for repeated recovery/reversal attribution. |
| `finance-v2-scoped-corrections` | 2 tests, 73 assertions passed for existing scoped workflows and the corrected policy expectation. |
| `finance-v2-ui-typecheck` | TypeScript/Vue typecheck passed before the latest reconciliation and exception-list changes. |
| `finance-v2-style-final` | Pint checked 22 PHP files and applied two style fixes, copied back to source. Later changes still require the final style gate. |
| `finance-v2-existing-regression` | 111 tests, 2,999 assertions, one failure. The failed test still expected rejection of owner-approved global rolling mode; it was changed to reject an unsupported mode, then passed in the focused run above. This is not evidence that the entire 111-test run passed. |

The final candidate still requires migration 40, all expanded `BillingCompletionV2Test` cases, the five-case multiprocess payment runner, PHP style, UI typecheck/build, OpenAPI/route contract validation, and the root-coordinated integrated regression. New tests cover paid and unpaid postpaid reconciliation, repeated incidents, cap-to-zero consumption, current PON/ODP selections, billing-only area metadata, static catalog compatibility, exact quote replay, and generic unallocated return totals. The new payment race must independently prove two PostgreSQL workers overlap, one competing correction succeeds and the other conflicts, caps reconcile, and immutable records cannot be changed.

At this checkpoint the latest changes are **implemented in source**, with **QA VERIFIED limited to the evidence above**. They are **not LIVE VERIFIED** and **not DEPLOYED by this workstream**. Live TriPay sandbox verification requires securely supplied credentials and is independent of synthetic ledger tests. No real payment, production cutover, or customer-network change was performed by this workstream. Authorized QA execution became unavailable before the final gates; no host builds/tests were substituted.
