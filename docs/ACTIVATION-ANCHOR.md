# Initial monthly billing anchor

PRD R02 permits a fixed monthly calendar initialized from activation or an organization default, with an explicit customer override. The calendar remains fixed after enrollment; an ordinary reconnect does not choose a new anchor.

## Policy and precedence

`billing_policies.anchor_mode` has two values:

| Mode | New account without a customer day override |
| --- | --- |
| `configured` | Copy the configured organization `anchor_day`. This remains the default for existing policies and requests that create a policy without the new field. |
| `activation_day` | Copy the WIB calendar day of the first verified service activation. This requires an explicit organization policy change. |

A non-null `customer_billing_overrides.anchor_day` takes precedence in both modes. A null customer day inherits the organization mode. The organization `anchor_day` remains required, validated from 1 through 31, and retained as the configured default; selecting activation mode does not erase it.

Enrollment still requires the existing provisioning admission: approved installation, matching applied desired version, and a matching verified online session. The activation date is the time that this first verification succeeds, interpreted in `Asia/Jakarta`. An earlier installation confirmation, desired-state request, cached observation, or unverified session does not establish the billing anchor. UTC January 30 at 17:30 is January 31 in WIB and therefore initializes day 31 in activation mode.

The resolved day is stored once in `billing_accounts.anchor_day`. The new nullable `anchor_source` records the initial provenance: `configured`, `activation_day`, or `customer_override`. Rows that existed before the migration remain null; a matching activation and anchor day does not prove historical provenance.

Changing organization or customer policy affects subsequent enrollments. It does not rewrite existing accounts, invoice snapshots, cycle rows, or payment allocations. Existing explicit rolling reactivation behavior remains separate: a verified restoration after a hold can deliberately revise a rolling calendar. `anchor_source` describes the original enrollment and does not claim to describe each later rolling revision. Existing rollover records and audit events retain that history.

## Month end and billing behavior

Day 29, 30, or 31 stays the stored day even when a shorter month clamps its boundary. For a day-31 calendar, January 31 leads to February 28, or February 29 in a leap year, then returns to March 31. It does not permanently become a day-28 or day-29 calendar.

Prepaid and postpaid use the same resolved anchor and existing calendar engine. Integer-IDR calculation, configured rounding, lead days, grace, first-period selection, postpaid issuance, discounts, isolation rules, and verified payment requirements are unchanged. Selecting activation mode does not choose an unresolved first-period or restoration policy.

## API and existing screens

`PUT /api/v1/organizations/{organization}/settings/billing` accepts an optional `anchor_mode` alongside the existing required settings and `expected_version`. For example, an authorized operator can select `activation_day` in the existing billing-policy form. `billing.read` and `billing.configure` are both required, with organization scope and the existing optimistic version check.

On update, omitting `anchor_mode` preserves the saved value under the organization lock. A client that does not yet send the field therefore cannot silently reset an opted-in policy. On creation, omission selects `configured`. Unsupported values are rejected with validation errors; a stale version remains a conflict. The existing policy audit records include the field when supplied.

Organization policy responses expose `anchor_mode`. Customer billing-policy responses also expose `effective.anchor_mode`: it is `configured` for an explicit customer day and otherwise follows the organization. In activation mode, `effective.anchor_day` still holds the stored organization default; the actual day is resolved only at enrollment or for an explicitly hypothetical preview. The existing screen labels activation mode as the activation date rather than presenting the default day as an enrolled calendar.

The subscription billing preview uses the same initial-anchor resolver after validating its hypothetical `activation_date`. Server-pinned product revision, price, mode, lead, grace, and rounding still override client-supplied terms. The response adds:

- `configured_anchor_mode`: the organization's selected mode, before customer-day precedence.
- `resolved_anchor_day`: the day used in this preview.
- `anchor_source`: `configured`, `activation_day`, or `customer_override`.

The preview retains `hypothetical_activation=true` and writes no account, invoice, or ledger row. It is not a promise to reset an existing account. The general standalone calendar preview keeps its existing explicit-day contract.

## Schema and rollback

Migration `2026_12_20_000028_add_billing_activation_anchor.php` adds a non-null `billing_policies.anchor_mode` with default `configured` and a database enum check, plus nullable `billing_accounts.anchor_source` with a database enum check. It does not backfill source provenance or alter pinned days. Apply the additive migration before enabling the new application code.

Rollback refuses when any policy selects `activation_day` or any account records `anchor_source=activation_day`, even if its organization policy has subsequently changed back. Such state needs a reviewed forward migration or a verified restore; deleting provenance or changing a policy solely to bypass this safeguard is not a rollback procedure. Rolling back the application alone also requires keeping activation-mode use disabled, because an older application does not understand that policy.

When neither condition exists, schema rollback removes only the new columns and their checks. Configured calendars and explicit customer overrides retain their original integer days. Reapplying the migration afterward leaves their source null because the removed provenance is no longer known. Historical invoices and money rows are never changed by this migration.

## Synthetic regression coverage

`tests/Feature/BillingActivationAnchorTest.php` is restricted to the isolated PostgreSQL `madn_test` database and forbids outbound HTTP. Its verified-state network fixtures are synthetic; they exercise actual enrollment, policy endpoints, scheduler, invoice generation, and manual-payment verification without claiming live router activation.

Coverage includes WIB day selection; January 31 through February and March in leap and non-leap years for prepaid and postpaid; scheduler replay and ledger totals; default and omitted-field compatibility; customer precedence; invalid values; preview parity and invalid date rejection; permission and organization scope; unchanged existing calendars after policy edits and another provisioning-worker pass; historical migration preservation; and populated rollback refusal. The existing provisioning and restoration suites continue to cover adapter admission and explicit rolling behavior. Execution evidence belongs to the isolated QA run and checkpoint, not to this coverage description.
