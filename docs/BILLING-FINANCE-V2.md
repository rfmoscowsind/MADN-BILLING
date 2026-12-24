# Billing and finance completion V2

This document records the M1.2/M1.3 implementation added during the 2026-12-20 completion run. It supplements `RECURRING-BILLING.md`, `BILLING-PAYMENTS.md`, and the OpenAPI contract. The owner-approved rules replace the earlier global fixed-resumption restriction and the earlier UI freeze. Source availability, synthetic QA, live verification, and deployment are separate states.

## Commercial terms and plan changes

Resumption and postpaid issuance follow customer override, then pinned product revision, then organization defaults. Nullable product values inherit the organization policy; a product revision can explicitly choose fixed or rolling resumption and earned or lead postpaid issuance. Enrollment pins the effective choices. Changing catalog defaults does not rewrite an existing account or an issued cycle. Catalog access types retain PPPoE, IPoE, and static support.

`PlanChangeController` provides compatible mapping options, a server-calculated preview, history, creation, cancellation, and reviewed rollback. A quote pins the current service, target product revision, original and target mappings, price difference, billing period, and network intent version. Creation requires the previewed amount and intent version. Reusing a request ID with changed commercial inputs conflicts.

| Change | Commercial and network behavior |
| --- | --- |
| Upgrade, pay first | Issue a separate plan-change invoice. Dispatch waits for verified settlement. The stored product revision changes only after provisioning verifies the new mapping and a fresh session. |
| Upgrade, next bill | Queue the authorized change; issue the measured difference after verified application, with the existing period end as the collection boundary. |
| Downgrade or next period | Wait for the period boundary. Prevent advance issuance of the old base price while the change is unresolved. |
| Delayed paid upgrade | Create an invoice review for the undelivered difference. Actual returned funds require a reference/date and append-only refund record; no transfer is invented. |
| Application across the quoted period boundary | Enter review-required state. The operator may request a new version restoring the original mapping; cancellation waits for verified readback and a fresh owned session. |
| Cancel an undispatched change | Require a durable null dispatch version and no active/ambiguous checkout. Preserve the original invoice and record a credit, or queue an explicit manual refund review if payment arrived while an independent hold prevented dispatch. |

An advance cycle may already exist when an upgrade is quoted. Its face value and calculation remain unchanged. The quote exposes `current_charge_idr`, `future_charge_idr`, and bounded `future_cycles` with immutable cycle/invoice IDs, original amount, target amount and supplement. Zero-value cycles without an invoice are included. The separate change invoice collects the combined supplement; no invoice history is rewritten. An unpaid pay-first request blocks issuance of later old-price cycles until it is resolved or cancelled. A verified downgrade creates correction reviews for already issued affected invoices and recalculates its reduction using actual chargeable days.

`POST .../subscriptions/{subscription}/plan-changes/{change}/rollback` requires `request_id`, the record's `current_intent_version`, a reason and explicit confirmation. It accepts only unresolved dispatched changes whose commercial product remains the original revision. It captures a new rollback intent version and source mapping, queues the standard provisioner, and remains `rollback_pending` until the current adapter/profile and fresh session prove restoration. Then it records cancellation and any invoice correction review. It never transfers money. A historical quote without `from_mapping_id` requires an explicitly selected, unique compatible original mapping; ambiguity fails with an actionable reconciliation message. Replays preserve the recorded request, reason, mapping and requested version.

The scheduler and hold reconciliation exclude cancelled, terminating, and terminated services from new billing or reactivation. Existing recurring and legacy opening debt remains collectible. A cancelled installation's explicitly retained installation cost remains collectible without reopening the order or enabling service.

Plan-change reads require `billing.read`, `subscriptions.read`, `catalog.read`, and `network.read`, plus service scope. Creation adds `subscriptions.manage`, `billing.issue`, and `network.provision`; cancellation adds `subscriptions.manage` and `billing.adjust`; rollback adds all three of `subscriptions.manage`, `billing.adjust`, and `network.provision`. The write endpoints recheck current permissions and scope while holding the same organization lock used for role and scope changes.

## Final billing and service holds

Verified service termination finalizes earned, unissued periods using the actual disabled projection timestamp converted to an exclusive WIB date. An operator completing the workflow later does not extend service charges to that later date. Existing issued invoices retain their face value and calculation; their applicable cutoff creates a correction review. Final earned postpaid invoices are collectible after retirement, with no reactivation. The account remains excluded from the ordinary scheduler. The finalizer runs under the lifecycle transaction and is replay-safe; more than 36 unissued periods requires explicit reconciliation before retirement.

Delivered next-bill upgrade debt observes the account's grace period, contributes to financial isolation, and appears in the grace cohort. Its original invoice is included in the financial hold's debt snapshot. Settlement may release only the settled financial hold; cuti, manual and security holds remain effective. Applying a verified service pause also flags affected plan-change invoices for correction. Open invoice reviews normally suppress payment eligibility, preventing a checkout or receipt from fixing an amount that is still being corrected.

There is one bounded exception for the original arrears that caused a verified financial restriction. If an active service has an open pause, a current verified restricted intent, and only interruption reviews against that snapshotted financial-hold debt, its unchanged invoice remains payable. Otherwise collection would wait for the final pause calculation while restoration waited for collection. The receipt audit records the pending interruption review, which remains open for an actual refund after service is restored and the pause closes. An independent cuti-only review, or any compensation, delivery/downgrade, or termination review, cannot use this exception. Paying original arrears still preserves any independent hold.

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

Resolve an outstanding invoice review before recording a separate payment correction against that allocation. This gives a delayed-delivery, interruption, downgrade or termination adjustment one authoritative calculation and applies the shared receipt cap once. Exact replays of existing payment correction records remain available.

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
| `000046_add_verified_plan_change_rollbacks` | Durable rollback request/mapping/version/proof fields and pending-work uniqueness; downward removal refuses recorded history. |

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

The evidence above belongs to the published development checkpoint. Its later canonical integration adds 12 focused test methods / 15 planned cases for advance-cycle supplements, review eligibility, final earned billing, financial grace/release, original-arrears interruption settlement and verified rollback. The first canonical focused group passed all then-present billing cases; the last three interruption cases belong to the subsequent integrated gate. Historical passes are not promoted to a current **QA VERIFIED** claim for unexecuted changes. They are **not LIVE VERIFIED** and **not DEPLOYED by this workstream**. Live TriPay sandbox verification requires securely supplied credentials and is independent of synthetic ledger tests. No real payment, production cutover, or customer-network change was performed by this workstream. All execution and final regression remain in the authorized lab; no host builds/tests are substituted.
