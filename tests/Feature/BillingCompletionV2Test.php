<?php

namespace Tests\Feature;

use App\Domain\Billing\RecurringBilling;
use App\Domain\Billing\SubscriptionChanges;
use App\Domain\Identity\OrganizationAccess;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class BillingCompletionV2Test extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2027-01-15 12:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_policy_inheritance_is_customer_then_product_then_global_and_pinned(): void
    {
        $f = $this->fixture(['resume_mode' => 'fixed_free', 'postpaid_issuance' => 'lead']);
        $account = DB::table('billing_accounts')->where('subscription_id', $f['sub'])->first();
        $this->assertSame('fixed_free', $account->resume_mode);
        $this->assertSame('lead', $account->postpaid_issuance);
        $this->putJson($f['base'].'/settings/billing', ['anchor_day' => 1, 'lead_days' => 7, 'grace_days' => 3,
            'rounding' => 'half_up', 'resume_mode' => 'rolling', 'expected_version' => 1])->assertOk();
        $this->assertSame('fixed_free', DB::table('billing_accounts')->where('subscription_id', $f['sub'])->value('resume_mode'));
        $this->putJson($f['base'].'/customers/'.$f['customer'].'/billing-policy', ['anchor_day' => null, 'resume_mode' => 'fixed_prorata', 'expected_version' => 0])->assertOk();
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/billing-preview', ['cycle_month' => '2027-02', 'activation_date' => '2027-02-01',
            'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0])->assertOk()
            ->assertJsonPath('data.configured_resume_mode', 'fixed_prorata')->assertJsonPath('data.configured_postpaid_issuance', 'lead');
        $this->postJson($f['base'].'/products', $this->product(['access_type' => 'static']))->assertCreated()->assertJsonPath('data.access_type', 'static');
    }

    public function test_mass_compensation_uses_current_pon_and_odp_assignments(): void
    {
        $f = $this->fixture();
        $other = $this->additionalService($f);
        $document = [
            'name' => 'Synthetic compensation PON', 'olt_ref' => 'synthetic-olt', 'pon_ref' => '1/1', 'root' => 'pon',
            'enclosures' => [
                ['id' => 'olt', 'label' => 'Synthetic OLT', 'kind' => 'olt', 'latitude' => null, 'longitude' => null],
                ['id' => 'odp-a', 'label' => 'Synthetic ODP A', 'kind' => 'odp', 'latitude' => null, 'longitude' => null],
                ['id' => 'odp-b', 'label' => 'Synthetic ODP B', 'kind' => 'odp', 'latitude' => null, 'longitude' => null],
            ],
            'nodes' => [
                ['id' => 'pon', 'label' => 'PON', 'kind' => 'root', 'enclosure_id' => 'olt'],
                ['id' => 'split', 'label' => 'PLC', 'kind' => 'splitter', 'enclosure_id' => 'olt', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2']]],
                ['id' => 'a', 'label' => 'Terminal A', 'kind' => 'terminal', 'enclosure_id' => 'odp-a'],
                ['id' => 'b', 'label' => 'Terminal B', 'kind' => 'terminal', 'enclosure_id' => 'odp-b'],
            ],
            'links' => [
                ['id' => 'root', 'from' => 'pon', 'port' => 'out', 'to' => 'split', 'physical_length_m' => null, 'geometry' => null],
                ['id' => 'branch-a', 'from' => 'split', 'port' => 'p1', 'to' => 'a', 'physical_length_m' => null, 'geometry' => null],
                ['id' => 'branch-b', 'from' => 'split', 'port' => 'p2', 'to' => 'b', 'physical_length_m' => null, 'geometry' => null],
            ],
            'assignments' => [['terminal' => 'a', 'subscription_id' => $f['sub']], ['terminal' => 'b', 'subscription_id' => $other['sub']]],
        ];
        $topology = $this->postJson($f['base'].'/network/topologies', ['request_id' => (string) Str::uuid(), 'reason' => 'Synthetic verified impact mapping', 'document' => $document])
            ->assertCreated()->json('data');
        $selector = ['scope' => 'pon', 'topology_id' => $topology['id'], 'topology_version' => 1];
        $this->postJson($f['base'].'/billing/compensations/preview', $selector)->assertOk()->assertJsonPath('data.count', 2);
        $this->postJson($f['base'].'/billing/compensations/preview', [...$selector, 'scope' => 'odp', 'enclosure_id' => 'odp-a'])->assertOk()
            ->assertJsonPath('data.count', 1)->assertJsonPath('data.subscription_ids.0', $f['sub']);
        $this->postJson($f['base'].'/billing/compensations/preview', [...$selector, 'topology_version' => 2])->assertConflict();
        $this->postJson($f['base'].'/billing/compensations/preview', ['scope' => 'customer', 'customer_id' => $f['customer']])->assertOk()->assertJsonPath('data.count', 2);
        Http::assertNothingSent();
    }

    public function test_pay_first_upgrade_waits_for_verified_payment_and_network_then_preserves_current_base_bill(): void
    {
        $f = $this->fixture();
        $this->settleCurrent($f);
        $target = $this->target($f, 300000);
        $quote = $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes/preview', $target)->assertOk()->json('data');
        $this->assertSame(54839, $quote['quoted_charge_idr']);
        $input = [...$target, 'request_id' => (string) Str::uuid(), 'expected_charge_idr' => $quote['quoted_charge_idr'],
            'expected_intent_version' => 1, 'reason' => 'Synthetic paid upgrade'];
        $created = $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes', $input)->assertCreated()
            ->assertJsonPath('data.status', 'awaiting_payment')->assertJsonPath('data.network_verified', false)->json('data');
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes', $input)->assertOk()->assertJsonPath('data.id', $created['id']);
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes', [...$input, 'expected_charge_idr' => 1])->assertConflict();
        $this->assertSame($f['product'], DB::table('subscriptions')->where('id', $f['sub'])->value('product_id'));
        $this->assertSame(1, DB::table('network_intents')->where('id', $f['intent'])->value('version'));
        $this->pay($f, $created['invoice_id'], 54839);
        $this->assertSame('network_pending', DB::table('subscription_plan_changes')->where('id', $created['id'])->value('status'));
        $this->assertSame($f['product'], DB::table('subscriptions')->where('id', $f['sub'])->value('product_id'));
        $this->verifyNetwork($f);
        $this->assertSame($target['product_id'], DB::table('subscriptions')->where('id', $f['sub'])->value('product_id'));
        $this->getJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes')->assertOk()->assertJsonPath('data.data.0.network_verified', true);
        $this->travelTo(CarbonImmutable::parse('2027-01-25 12:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, (new RecurringBilling)->run($f['org'])['issued']);
        $this->assertSame(300000, DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->where('period_start', '2027-02-01')->value('amount_idr'));
        $this->assertSame(200000, DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->where('period_start', '2027-01-01')->value('amount_idr'));
        Http::assertNothingSent();
    }

    public function test_next_bill_upgrade_issues_exact_difference_only_after_verified_application(): void
    {
        $f = $this->fixture();
        $this->settleCurrent($f);
        $target = [...$this->target($f, 300000), 'mode' => 'next_bill'];
        $change = $this->change($f, $target);
        $this->assertNull($change['invoice_id']);
        $this->assertSame('network_pending', $change['status']);
        $this->travelTo(CarbonImmutable::parse('2027-01-16 12:00:00', 'Asia/Jakarta'));
        $this->verifyNetwork($f);
        $row = DB::table('subscription_plan_changes')->where('id', $change['id'])->first();
        $this->assertSame(51613, $row->actual_charge_idr);
        $invoice = DB::table('invoices')->where('id', $row->invoice_id)->first();
        $this->assertSame('2027-02-01', $invoice->due_on);
        $this->assertSame(51613, $invoice->amount_idr);
        $this->assertSame(0, $row->refund_due_idr);
    }

    public function test_delayed_paid_upgrade_exposes_refund_due_without_automatic_funds(): void
    {
        $f = $this->fixture();
        $this->settleCurrent($f);
        $change = $this->change($f, $this->target($f, 300000));
        $this->pay($f, $change['invoice_id'], $change['quoted_charge_idr']);
        $this->travelTo(CarbonImmutable::parse('2027-01-16 12:00:00', 'Asia/Jakarta'));
        $this->verifyNetwork($f);
        $this->getJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes')->assertOk()
            ->assertJsonPath('data.data.0.refund_outstanding_idr', 3226);
        $this->assertSame(0, DB::table('payment_corrections')->where('organization_id', $f['org'])->count());
        Http::assertNothingSent();
    }

    public function test_downgrade_waits_for_boundary_and_blocks_old_advance_invoice(): void
    {
        $f = $this->fixture();
        $this->settleCurrent($f);
        $target = $this->target($f, 100000);
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes/preview', [...$target, 'mode' => 'next_bill'])->assertUnprocessable();
        $change = $this->change($f, $target);
        $this->assertSame('scheduled', $change['status']);
        $this->assertSame('2027-02-01', $change['scheduled_on']);
        $this->travelTo(CarbonImmutable::parse('2027-01-25 12:00:00', 'Asia/Jakarta'));
        $this->assertSame(0, (new RecurringBilling)->run($f['org'])['issued']);
        $this->assertSame(1, DB::table('network_intents')->where('id', $f['intent'])->value('version'));
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'Asia/Jakarta'));
        $this->assertSame(['queued' => 1, 'blocked' => 0], SubscriptionChanges::processDue($f['org']));
        $this->verifyNetwork($f);
        $this->assertSame(1, (new RecurringBilling)->run($f['org'])['issued']);
        $this->assertSame(100000, DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->where('period_start', '2027-02-01')->value('amount_idr'));
        $this->assertSame(1, DB::table('billing_accounts')->where('subscription_id', $f['sub'])->value('anchor_day'));
    }

    public function test_plan_change_rejects_stale_price_version_mapping_and_duplicate_pending_change(): void
    {
        $f = $this->fixture();
        $target = $this->target($f, 300000);
        $body = [...$target, 'request_id' => (string) Str::uuid(), 'expected_charge_idr' => 1, 'expected_intent_version' => 1, 'reason' => 'Synthetic stale quote'];
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes', $body)->assertConflict();
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes/preview', [...$target, 'mapping_id' => (string) Str::uuid()])->assertNotFound();
        $this->change($f, $target);
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes', [...$body, 'request_id' => (string) Str::uuid(), 'expected_charge_idr' => 54839])->assertConflict();
        $this->assertSame(1, DB::table('subscription_plan_changes')->where('organization_id', $f['org'])->count());
    }

    public static function compensations(): array
    {
        return [['nominal', 10000, 190000], ['percent_bps', 2500, 150000], ['free_days', 3, 178571]];
    }

    public function test_plan_options_and_undispatched_cancellation_preserve_invoice_history(): void
    {
        $f = $this->fixture();
        $target = $this->target($f, 300000);
        $this->postJson($f['base'].'/products', $this->product(['monthly_price_idr' => 400000]))->assertCreated();
        $this->getJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-change-options')->assertOk()
            ->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.mapping_id', $target['mapping_id']);
        $change = $this->change($f, $target);
        $body = ['reason' => 'Customer withdrew before payment'];
        $url = $f['base'].'/subscriptions/'.$f['sub'].'/plan-changes/'.$change['id'].'/cancel';
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($url, $body)->assertOk();
        $this->postJson($url, ['reason' => 'Different reason'])->assertConflict();
        $invoice = DB::table('invoices')->where('id', $change['invoice_id'])->first();
        $this->assertSame(54839, $invoice->amount_idr);
        $this->assertSame(0, $invoice->net_idr);
        $this->assertNotNull($invoice->waived_at);
        $this->assertSame(1, DB::table('invoice_adjustments')->where('invoice_id', $invoice->id)->count());
        $this->assertSame(1, DB::table('network_intents')->where('id', $f['intent'])->value('version'));
        $paidChange = $this->change($f, $target);
        $this->pay($f, $paidChange['invoice_id'], $paidChange['quoted_charge_idr']);
        $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes/'.$paidChange['id'].'/cancel', $body)->assertConflict();
    }

    public function test_compensation_rejects_changed_target_identities_even_when_count_is_unchanged(): void
    {
        $f = $this->fixture();
        $area = $this->areaFixture($f['org']);
        $other = $this->additionalService($f);
        DB::table('service_locations')->where('id', $f['location'])->update(['area_scope_id' => $area]);
        $selector = ['scope' => 'area', 'area_id' => $area];
        $preview = $this->postJson($f['base'].'/billing/compensations/preview', $selector)->assertOk()->json('data');
        DB::table('service_locations')->where('id', $f['location'])->update(['area_scope_id' => null]);
        DB::table('service_locations')->where('id', $other['location'])->update(['area_scope_id' => $area]);
        $body = [...$selector, 'request_id' => (string) Str::uuid(), 'incident_reference' => 'changed-affected-set', 'evidence_reference' => 'synthetic-scope-review',
            'source' => 'manual', 'outage_minutes' => 30, 'kind' => 'nominal', 'value' => 10000, 'starts_on' => '2027-01-15',
            'reason' => 'Reviewed original affected services', 'expected_count' => $preview['count'], 'expected_target_hash' => $preview['target_hash'],
            'impact_verified' => true, 'cap_to_cycle' => true];
        $this->postJson($f['base'].'/billing/compensations', $body)->assertConflict();
        $this->assertSame(0, DB::table('compensation_grants')->where('organization_id', $f['org'])->count());
    }

    public function test_scoped_finance_excludes_mixed_receipts_and_enforces_object_boundaries(): void
    {
        $f = $this->fixture();
        $area = $this->areaFixture($f['org']);
        DB::table('service_locations')->where('id', $f['location'])->update(['area_scope_id' => $area]);
        $other = $this->additionalService($f);
        (new RecurringBilling)->run($f['org']);
        $invoiceIds = DB::table('invoices')->where('organization_id', $f['org'])->where('kind', 'recurring')->pluck('id')->all();
        $payment = $this->postJson($f['base'].'/payments/verify', ['request_id' => (string) Str::uuid(), 'invoice_ids' => $invoiceIds,
            'amount_idr' => 400000, 'method' => 'cash', 'reference' => 'synthetic-mixed-scopes', 'confirmed' => true])->assertCreated()->json('data.id');
        $member = $this->identityUser();
        $this->memberFixture($f['org'], $member, OrganizationAccess::PERMISSIONS, ['all' => false, 'area_ids' => [$area]]);
        $this->identitySignIn($member);
        $this->getJson($f['base'].'/finance/report?from=2027-01-01&to=2027-01-31')->assertOk()
            ->assertJsonPath('data.collection.invoiced_idr', 200000)->assertJsonPath('data.collection.settled_idr', 200000)
            ->assertJsonPath('data.receipts.principal_idr', 0)->assertJsonCount(1, 'data.areas');
        $this->getJson($f['base'].'/invoices')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson($f['base'].'/payments')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson($f['base'].'/payments/'.$payment.'/corrections')->assertNotFound();
        $this->getJson($f['base'].'/subscriptions/'.$other['sub'].'/plan-changes')->assertNotFound();
        $this->postJson($f['base'].'/billing/compensations/preview', ['scope' => 'subscriptions', 'subscription_ids' => [$other['sub']]])->assertNotFound();
        $this->getJson($f['base'].'/finance/summary')->assertForbidden();
    }

    public function test_finance_cross_tenant_and_read_only_member_cannot_record_corrections(): void
    {
        $f = $this->fixture();
        (new RecurringBilling)->run($f['org']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->first();
        $payment = $this->pay($f, $invoice->id, $invoice->amount_idr);
        $foreign = $this->fixture();
        $this->getJson($foreign['base'].'/payments/'.$payment.'/corrections')->assertNotFound();
        $this->getJson($foreign['base'].'/subscriptions/'.$f['sub'].'/plan-changes')->assertNotFound();
        $this->identitySignIn($f['user']);
        $reader = $this->identityUser();
        $this->memberFixture($f['org'], $reader, ['billing.read', 'payments.read', 'subscriptions.read']);
        $this->identitySignIn($reader);
        $this->getJson($f['base'].'/payments/'.$payment.'/corrections')->assertOk()->assertJsonPath('data.allocations.0.invoice_id', $invoice->id);
        $this->postJson($f['base'].'/payments/'.$payment.'/corrections', $this->correctionBody($invoice->id))->assertForbidden();
        $this->assertSame(0, DB::table('payment_corrections')->where('organization_id', $f['org'])->count());
    }

    public function test_scoped_holds_discounts_reviews_and_policy_cannot_affect_hidden_service(): void
    {
        $f = $this->fixture();
        $area = $this->areaFixture($f['org']);
        DB::table('service_locations')->where('id', $f['location'])->update(['area_scope_id' => $area]);
        $other = $this->additionalService($f);
        (new RecurringBilling)->run($f['org']);
        $reviews = [];
        foreach (DB::table('invoices')->where('organization_id', $f['org'])->where('kind', 'recurring')->get() as $invoice) {
            $id = (string) Str::uuid();
            DB::table('billing_review_items')->insert(['id' => $id, 'organization_id' => $f['org'], 'subscription_id' => $invoice->subscription_id,
                'invoice_id' => $invoice->id, 'reason' => 'synthetic_scoped_review', 'created_at' => now()]);
            $reviews[$invoice->subscription_id] = $id;
        }
        $member = $this->identityUser();
        $this->memberFixture($f['org'], $member, OrganizationAccess::PERMISSIONS, ['all' => false, 'area_ids' => [$area]]);
        $this->identitySignIn($member);
        $visible = $f['base'].'/subscriptions/'.$f['sub'];
        $hidden = $f['base'].'/subscriptions/'.$other['sub'];
        $this->getJson($hidden.'/holds')->assertNotFound();
        $this->postJson($hidden.'/holds', ['kind' => 'manual', 'reason' => 'Hidden hold'])->assertNotFound();
        $hold = $this->postJson($visible.'/holds', ['kind' => 'manual', 'reason' => 'Scoped maintenance'])->assertCreated()->json('data.id');
        $this->getJson($visible.'/holds')->assertOk()->assertJsonCount(1, 'data.data');
        $this->postJson($visible.'/holds/'.$hold.'/release', ['reason' => 'Scoped maintenance completed'])->assertOk();
        $discount = ['request_id' => (string) Str::uuid(), 'kind' => 'nominal', 'value' => 10000, 'starts_on' => '2027-01-15', 'cycle_limit' => 1, 'reason' => 'Scoped discount'];
        $this->postJson($hidden.'/discounts', $discount)->assertNotFound();
        $grant = $this->postJson($visible.'/discounts', $discount)->assertCreated()->json('data.id');
        $this->getJson($visible.'/discounts')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson($hidden.'/discounts')->assertNotFound();
        $this->postJson($visible.'/discounts/'.$grant.'/close', ['reason' => 'Reviewed cancellation'])->assertOk();
        $this->getJson($f['base'].'/billing/reviews')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson($f['base'].'/billing/reviews/'.$reviews[$other['sub']])->assertNotFound();
        $this->getJson($f['base'].'/billing/reviews/'.$reviews[$f['sub']])->assertOk()->assertJsonPath('data.delta_idr', 0);
        $resolve = ['expected_delta_idr' => 0, 'note' => 'Verified unchanged calculation', 'confirmed' => true];
        $this->postJson($f['base'].'/billing/reviews/'.$reviews[$other['sub']].'/resolve', $resolve)->assertNotFound();
        $this->postJson($f['base'].'/billing/reviews/'.$reviews[$f['sub']].'/resolve', $resolve)->assertCreated();
        $this->getJson($hidden.'/isolation-exception')->assertNotFound();
        $this->getJson($visible.'/isolation-exception')->assertOk();
        $this->putJson($hidden.'/isolation-exception', ['enabled' => true, 'expires_on' => null, 'reason' => 'Hidden exception', 'expected_version' => 0])->assertNotFound();
        $this->putJson($visible.'/isolation-exception', ['enabled' => true, 'expires_on' => null, 'reason' => 'Scoped exception', 'expected_version' => 0])->assertOk();
        $this->getJson($f['base'].'/settings/billing')->assertForbidden();
        $policy = ['anchor_day' => null, 'resume_mode' => 'rolling', 'expected_version' => 0];
        $customerPath = $f['base'].'/customers/'.$f['customer'].'/billing-policy';
        $this->getJson($customerPath)->assertOk()->assertJsonPath('data.can_configure', false);
        $this->putJson($customerPath, $policy)->assertForbidden();
        $this->identitySignIn($f['user']);
        DB::table('service_locations')->where('id', $other['location'])->update(['area_scope_id' => $area]);
        $this->identitySignIn($member);
        $this->putJson($customerPath, $policy)->assertOk()->assertJsonPath('data.resume_mode', 'rolling');
        Http::assertNothingSent();
    }

    #[DataProvider('compensations')]
    public function test_compensation_is_audited_idempotent_and_applied_to_one_future_cycle(string $kind, int $value, int $expected): void
    {
        $f = $this->fixture();
        $this->settleCurrent($f);
        $before = DB::table('invoices')->where('subscription_id', $f['sub'])->first();
        $selector = ['scope' => 'subscriptions', 'subscription_ids' => [$f['sub']]];
        $this->postJson($f['base'].'/billing/compensations/preview', $selector)->assertOk()->assertJsonPath('data.count', 1);
        $body = [...$selector, 'request_id' => (string) Str::uuid(), 'incident_reference' => 'synthetic-incident', 'evidence_reference' => 'synthetic-verified-report',
            'source' => 'manual', 'outage_minutes' => 180, 'kind' => $kind, 'value' => $value, 'starts_on' => '2027-01-15', 'reason' => 'Verified synthetic disruption',
            'expected_count' => 1, 'expected_target_hash' => hash('sha256', json_encode([$f['sub']], JSON_THROW_ON_ERROR)), 'impact_verified' => true, 'cap_to_cycle' => true];
        $first = $this->postJson($f['base'].'/billing/compensations', $body)->assertCreated()->json('data.id');
        $this->postJson($f['base'].'/billing/compensations', $body)->assertOk()->assertJsonPath('data.id', $first);
        $this->postJson($f['base'].'/billing/compensations', [...$body, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->assertEquals($before, DB::table('invoices')->where('id', $before->id)->first());
        $this->travelTo(CarbonImmutable::parse('2027-01-25 12:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, (new RecurringBilling)->run($f['org'])['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->where('period_start', '2027-02-01')->first();
        $this->assertSame($expected, $invoice->amount_idr);
        $this->assertSame(200000 - $expected, DB::table('compensation_grants')->where('organization_id', $f['org'])->value('applied_idr'));
        $this->assertSame(0, (new RecurringBilling)->run($f['org'])['issued']);
        Http::assertNothingSent();
    }

    public function test_automatic_compensation_requires_explicit_verified_policy_and_threshold(): void
    {
        $f = $this->fixture();
        $body = ['scope' => 'subscriptions', 'subscription_ids' => [$f['sub']], 'request_id' => (string) Str::uuid(), 'incident_reference' => 'synthetic-auto',
            'evidence_reference' => 'synthetic-verified-event', 'source' => 'verified_automatic', 'outage_minutes' => 30, 'kind' => 'nominal', 'value' => 10000,
            'starts_on' => '2027-01-15', 'reason' => 'Verified event', 'expected_count' => 1,
            'expected_target_hash' => hash('sha256', json_encode([$f['sub']], JSON_THROW_ON_ERROR)), 'impact_verified' => true, 'cap_to_cycle' => true];
        $this->postJson($f['base'].'/billing/compensations', $body)->assertConflict();
        $this->putJson($f['base'].'/settings/compensation', ['automatic_enabled' => true, 'minimum_minutes' => 60, 'kind' => 'nominal', 'value' => 10000,
            'detection_verified_reference' => null, 'expected_version' => 0])->assertUnprocessable();
        $this->putJson($f['base'].'/settings/compensation', ['automatic_enabled' => true, 'minimum_minutes' => 60, 'kind' => 'nominal', 'value' => 10000,
            'detection_verified_reference' => 'lab-evidence', 'expected_version' => 0])->assertOk();
        $this->postJson($f['base'].'/billing/compensations', $body)->assertConflict();
        $this->postJson($f['base'].'/billing/compensations', [...$body, 'outage_minutes' => 60])->assertCreated();
    }

    public static function postpaidPayments(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('postpaidPayments')]
    public function test_postpaid_compensation_requires_audited_credit_or_actual_refund_and_is_not_reapplied(bool $paid): void
    {
        $f = $this->fixture(['billing_mode' => 'postpaid', 'postpaid_issuance' => 'lead']);
        $this->travelTo(CarbonImmutable::parse('2027-01-25 12:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, (new RecurringBilling)->run($f['org'])['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->first();
        $this->assertSame('postpaid_lead', $invoice->issuance_basis);
        $payment = $paid ? $this->pay($f, $invoice->id, 200000) : null;
        $original = DB::table('invoices')->where('id', $invoice->id)->first();
        $body = $this->postpaidCompensation($f, 'postpaid-event-one', 10000);
        $batch = $this->postJson($f['base'].'/billing/compensations', $body)->assertCreated()->json('data');
        $this->assertSame($invoice->id, $batch['grants'][0]['target_invoice_id']);
        $this->assertEquals($original, DB::table('invoices')->where('id', $invoice->id)->first());
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->value('id');
        $preview = $this->getJson($f['base'].'/billing/reviews/'.$review)->assertOk()->assertJsonPath('data.delta_idr', 10000)
            ->assertJsonPath('data.kind', $paid ? 'refund' : 'credit');
        $this->assertCount(1, $preview->json('data.compensations'));
        $resolve = ['expected_delta_idr' => 10000, 'note' => 'Approved postpaid adjustment', 'confirmed' => true,
            'reference' => $paid ? 'postpaid-refund-one' : null, 'returned_on' => $paid ? '2027-01-25' : null];
        if ($paid) {
            $this->postJson($f['base'].'/billing/reviews/'.$review.'/resolve', [...$resolve, 'reference' => null])->assertUnprocessable();
        }
        $this->postJson($f['base'].'/billing/reviews/'.$review.'/resolve', $resolve)->assertCreated();
        $this->postJson($f['base'].'/billing/reviews/'.$review.'/resolve', $resolve)->assertOk();
        $this->postJson($f['base'].'/billing/compensations', $body)->assertOk();
        $this->assertSame(10000, DB::table('compensation_grants')->where('batch_id', $batch['id'])->value('applied_idr'));
        $this->postJson($f['base'].'/billing/compensations', $this->postpaidCompensation($f, 'postpaid-event-two', 5000))->assertCreated();
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->value('id');
        $this->getJson($f['base'].'/billing/reviews/'.$review)->assertOk()->assertJsonPath('data.delta_idr', 5000);
        $this->postJson($f['base'].'/billing/reviews/'.$review.'/resolve', [...$resolve, 'expected_delta_idr' => 5000,
            'reference' => $paid ? 'postpaid-refund-two' : null])->assertCreated();
        $current = DB::table('invoices')->where('id', $invoice->id)->first();
        $this->assertSame(200000, $current->amount_idr);
        $this->assertSame(185000, $current->net_idr);
        $this->assertSame(15000, $current->credited_idr);
        $this->assertSame(0, DB::table('compensation_grants')->where('organization_id', $f['org'])->whereNull('consumed_at')->count());
        if ($paid) {
            $this->assertSame(200000, DB::table('payments')->where('id', $payment)->value('amount_idr'));
            $this->assertSame(200000, DB::table('payment_allocations')->where('payment_id', $payment)->value('amount_idr'));
        } else {
            $this->pay($f, $invoice->id, 185000);
        }
        $this->travelTo(CarbonImmutable::parse('2027-02-25 12:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, (new RecurringBilling)->run($f['org'])['issued']);
        $this->assertSame(200000, DB::table('invoices')->where('subscription_id', $f['sub'])->where('period_start', '2027-02-01')->value('amount_idr'));
        Http::assertNothingSent();
    }

    public function test_postpaid_reconciliation_caps_all_grants_once_when_invoice_becomes_zero(): void
    {
        $f = $this->fixture(['billing_mode' => 'postpaid', 'postpaid_issuance' => 'lead']);
        $this->travelTo(CarbonImmutable::parse('2027-01-25 12:00:00', 'Asia/Jakarta'));
        (new RecurringBilling)->run($f['org']);
        for ($index = 1; $index <= 3; $index++) {
            $this->postJson($f['base'].'/billing/compensations', $this->postpaidCompensation($f, 'capped-'.$index, 500000))->assertCreated();
        }
        $review = DB::table('billing_review_items')->where('organization_id', $f['org'])->whereNull('resolved_at')->value('id');
        $this->postJson($f['base'].'/billing/reviews/'.$review.'/resolve', ['expected_delta_idr' => 200000, 'note' => 'Cap approved to full bill', 'confirmed' => true])->assertCreated();
        $this->assertSame(3, DB::table('compensation_grants')->where('organization_id', $f['org'])->whereNotNull('consumed_at')->count());
        $this->assertSame(200000, (int) DB::table('compensation_grants')->where('organization_id', $f['org'])->sum('applied_idr'));
        $this->assertSame(2, DB::table('compensation_grants')->where('organization_id', $f['org'])->where('applied_idr', 0)->count());
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->first();
        $this->assertSame(0, $invoice->net_idr);
        $this->assertNotNull($invoice->waived_at);
    }

    public function test_billing_only_compensation_actor_reads_only_assigned_area_metadata(): void
    {
        $f = $this->fixture();
        $area = $this->areaFixture($f['org']);
        $this->areaFixture($f['org']);
        DB::table('service_locations')->where('id', $f['location'])->update(['area_scope_id' => $area]);
        $staff = $this->identityUser();
        $this->memberFixture($f['org'], $staff, ['billing.read', 'subscriptions.read', 'billing.discounts'], ['all' => false, 'area_ids' => [$area]]);
        $this->identitySignIn($staff);
        $this->getJson($f['base'].'/access-scopes')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $area);
        $this->postJson($f['base'].'/billing/compensations/preview', ['scope' => 'area', 'area_id' => $area])->assertOk()->assertJsonPath('data.count', 1);
    }

    public function test_manual_partial_mixed_reversal_records_exact_recovery_without_mutating_original_ledger(): void
    {
        $f = $this->fixture();
        (new RecurringBilling)->run($f['org']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->first();
        $payment = $this->pay($f, $invoice->id, $invoice->amount_idr + 5000, 'Synthetic excess');
        $beforeInvoice = DB::table('invoices')->where('id', $invoice->id)->first();
        $beforePayment = DB::table('payments')->where('id', $payment)->first();
        $body = $this->correctionBody($invoice->id, ['unallocated_idr' => 3000]);
        $response = $this->postJson($f['base'].'/payments/'.$payment.'/corrections', $body)->assertCreated()
            ->assertJsonPath('data.principal_idr', 53000)->assertJsonPath('data.provider_transfer_performed', false);
        $this->postJson($f['base'].'/payments/'.$payment.'/corrections', $body)->assertOk()->assertJsonPath('data.id', $response->json('data.id'));
        $this->assertEquals($beforeInvoice, DB::table('invoices')->where('id', $invoice->id)->first());
        $this->assertEquals($beforePayment, DB::table('payments')->where('id', $payment)->first());
        $replacement = $response->json('data.items.0.recovery_invoice_id');
        $this->assertSame(50000, DB::table('invoices')->where('id', $replacement)->value('amount_idr'));
        $this->assertSame(0, DB::table('service_holds')->where('subscription_id', $f['sub'])->count());
        $this->pay($f, $replacement, 50000);
        $this->getJson($f['base'].'/payments/'.$payment.'/corrections')->assertOk()->assertJsonPath('data.balance.principal_remaining_idr', 152000);
        Http::assertNothingSent();
    }

    public function test_refund_streams_share_caps_and_fee_returns_are_separate(): void
    {
        $f = $this->fixture();
        (new RecurringBilling)->run($f['org']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->first();
        $payment = $this->pay($f, $invoice->id, $invoice->amount_idr + 5000, 'Synthetic excess');
        DB::table('payments')->where('id', $payment)->update(['method' => 'tripay', 'verified_by' => null, 'gateway_fee_idr' => 2500]);
        $body = $this->correctionBody($invoice->id, ['kind' => 'refund', 'unallocated_idr' => 5000, 'gateway_fee_idr' => 2000, 'recovery_due_on' => null]);
        $this->postJson($f['base'].'/payments/'.$payment.'/corrections', $body)->assertCreated();
        $this->postJson($f['base'].'/payments/'.$payment.'/refund', ['amount_idr' => 1, 'reference' => 'duplicate-excess', 'reason' => 'Must fail',
            'returned_on' => '2027-01-15', 'confirmed' => true])->assertConflict();
        $this->postJson($f['base'].'/payments/'.$payment.'/corrections', [...$body, 'request_id' => (string) Str::uuid(), 'evidence_reference' => 'over-fee',
            'items' => [], 'unallocated_idr' => 0, 'gateway_fee_idr' => 501])->assertConflict();
        $this->postJson($f['base'].'/payments/'.$payment.'/corrections', [...$body, 'request_id' => (string) Str::uuid(), 'evidence_reference' => 'over-allocation',
            'items' => [['invoice_id' => $invoice->id, 'amount_idr' => 150001]], 'unallocated_idr' => 0, 'gateway_fee_idr' => 0])->assertConflict();
        $this->getJson($f['base'].'/finance/summary')->assertOk()->assertJsonPath('data.refunded_idr', 55000)
            ->assertJsonPath('data.gateway_fee_returned_idr', 2000)->assertJsonPath('data.net_received_idr', 150000);
        $this->getJson($f['base'].'/payments/exceptions')->assertOk()->assertJsonPath('data.data.0.remaining_idr', 0)
            ->assertJsonPath('data.data.0.correction_returned_idr', 5000);
    }

    public function test_finance_report_distinguishes_collection_cohorts_receipts_returns_and_wib_dates(): void
    {
        $f = $this->fixture();
        (new RecurringBilling)->run($f['org']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->first();
        $payment = $this->pay($f, $invoice->id, 200000);
        $this->postJson($f['base'].'/payments/'.$payment.'/corrections', $this->correctionBody($invoice->id,
            ['kind' => 'refund', 'recovery_due_on' => null]))->assertCreated();
        $future = (string) Str::uuid();
        DB::table('invoices')->insert(['id' => $future, 'organization_id' => $f['org'], 'subscription_id' => $f['sub'], 'kind' => 'recurring',
            'issued_on' => '2027-01-14', 'due_on' => '2027-01-16', 'amount_idr' => 10000, 'period_start' => '2027-03-01', 'period_end' => '2027-04-01',
            'isolation_eligible_on' => '2027-01-20', 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->getJson($f['base'].'/finance/report?from=2027-01-01&to=2027-01-31')->assertOk();
        $r->assertJsonPath('data.collection.invoiced_idr', 210000)->assertJsonPath('data.collection.settled_idr', 150000)
            ->assertJsonPath('data.collection.outstanding_idr', 10000)->assertJsonPath('data.collection.rate_bps', 7142)
            ->assertJsonPath('data.receipts.principal_idr', 200000)->assertJsonPath('data.receipts.refunded_principal_idr', 50000)
            ->assertJsonPath('data.receipts.net_principal_idr', 150000)->assertJsonPath('data.cohorts.due_soon.count', 1)
            ->assertJsonCount(31, 'data.daily')->assertJsonPath('data.daily.14.received_principal_idr', 200000);
        $this->getJson($f['base'].'/finance/cohorts/due_soon')->assertOk()->assertJsonPath('data.data.0.id', $future);
        $this->getJson($f['base'].'/finance/report?from=2027-01-01&to=2028-12-31')->assertUnprocessable();
        $this->getJson($f['base'].'/finance/report?from=2027-02-01&to=2027-01-01')->assertUnprocessable();
    }

    public function test_collection_attributes_repeated_reversal_and_refund_to_original_invoice(): void
    {
        $f = $this->fixture();
        (new RecurringBilling)->run($f['org']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->first();
        $payment = $this->pay($f, $invoice->id, 200000);
        $first = $this->postJson($f['base'].'/payments/'.$payment.'/corrections', $this->correctionBody($invoice->id))->assertCreated()->json('data.items.0.recovery_invoice_id');
        $url = $f['base'].'/finance/report?from=2027-01-01&to=2027-01-31';
        $this->getJson($url)->assertOk()->assertJsonPath('data.collection.invoiced_idr', 200000)
            ->assertJsonPath('data.collection.settled_idr', 150000)->assertJsonPath('data.collection.outstanding_idr', 50000);
        $firstPayment = $this->pay($f, $first, 50000);
        $second = $this->postJson($f['base'].'/payments/'.$firstPayment.'/corrections', $this->correctionBody($first,
            ['items' => [['invoice_id' => $first, 'amount_idr' => 20000]]]))->assertCreated()->json('data.items.0.recovery_invoice_id');
        $this->postJson($f['base'].'/payments/'.$firstPayment.'/corrections', $this->correctionBody($first,
            ['kind' => 'refund', 'recovery_due_on' => null, 'items' => [['invoice_id' => $first, 'amount_idr' => 10000]]]))->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.collection.settled_idr', 170000)->assertJsonPath('data.collection.outstanding_idr', 20000);
        $secondPayment = $this->pay($f, $second, 20000);
        $this->postJson($f['base'].'/payments/'.$secondPayment.'/corrections', $this->correctionBody($second,
            ['kind' => 'refund', 'recovery_due_on' => null, 'items' => [['invoice_id' => $second, 'amount_idr' => 5000]]]))->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.collection.invoiced_idr', 200000)
            ->assertJsonPath('data.collection.settled_idr', 185000)->assertJsonPath('data.collection.outstanding_idr', 0)
            ->assertJsonPath('data.collection.rate_bps', 9250)->assertJsonPath('data.receipts.net_principal_idr', 185000);
    }

    private function fixture(array $terms = []): array
    {
        $user = User::create(['name' => 'Synthetic finance operator', 'phone' => '+62869000'.str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT), 'password' => Hash::make('synthetic-fixture-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic billing V2', 'slug' => 'billing-v2-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson("$base/customers", ['name' => 'Synthetic account', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic site', 'address' => 'Synthetic address'])->assertCreated()->json('data.id');
        $product = $this->postJson("$base/products", $this->product($terms))->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free'])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $this->putJson("$base/settings/billing", ['anchor_day' => 1, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'expected_version' => 0])->assertOk();
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic routing'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic pool', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1, 'local_profile' => 'synthetic', 'radius_group' => 'synthetic'])->assertCreated()->json('data.id');
        $intent = $this->postJson("$base/subscriptions/$sub/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping, 'ip_address' => '192.0.2.10', 'pppoe_username' => 'synthetic-user'])->assertCreated()->json('data.id');
        DB::table('network_intents')->where('id', $intent)->update(['desired_state' => 'enabled', 'applied_state' => 'enabled', 'applied_version' => 1,
            'applied_at' => now(), 'installation_confirmed_at' => now(), 'installation_confirmed_by' => $user->id,
            'installation_note' => 'Synthetic verified adapter fixture', 'first_period' => 'prorata', 'activation_verified_at' => now()]);
        DB::table('provisioning_outbox')->where('intent_id', $intent)->update(['status' => 'applied', 'reason' => 'synthetic_verified', 'applied_at' => now()]);
        RecurringBilling::enroll(DB::table('subscriptions')->where('id', $sub)->first(), DB::table('network_intents')->where('id', $intent)->first());
        DB::table('billing_accounts')->where('subscription_id', $sub)->update(['activated_on' => '2027-01-01']);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $intent]);

        return compact('user', 'org', 'base', 'customer', 'location', 'product', 'sub', 'nas', 'intent', 'pool', 'mapping');
    }

    private function additionalService(array $f): array
    {
        $base = $f['base'];
        $location = $this->postJson($base.'/customers/'.$f['customer'].'/locations', ['label' => 'Second synthetic site', 'address' => 'Synthetic second address'])->assertCreated()->json('data.id');
        $sub = $this->postJson($base.'/customers/'.$f['customer'].'/locations/'.$location.'/subscriptions', ['request_id' => (string) Str::uuid(), 'product_id' => $f['product'], 'product_revision' => 1])->assertCreated()->json('data.id');
        $order = $this->postJson($base.'/subscriptions/'.$sub.'/installation-order', ['installation_fee_idr' => 0, 'installation_timing' => 'free'])->assertCreated()->json('data.id');
        $this->postJson($base.'/installation-orders/'.$order.'/approve', ['expected_version' => 1])->assertOk();
        $intent = $this->postJson($base.'/subscriptions/'.$sub.'/network-intent', ['nas_id' => $f['nas'], 'pool_id' => $f['pool'], 'mapping_id' => $f['mapping'],
            'ip_address' => '192.0.2.11', 'pppoe_username' => 'synthetic-second'])->assertCreated()->json('data.id');
        DB::table('network_intents')->where('id', $intent)->update(['desired_state' => 'enabled', 'applied_state' => 'enabled', 'applied_version' => 1,
            'applied_at' => now(), 'installation_confirmed_at' => now(), 'installation_confirmed_by' => $f['user']->id,
            'installation_note' => 'Synthetic verified fixture', 'first_period' => 'prorata', 'activation_verified_at' => now()]);
        DB::table('provisioning_outbox')->where('intent_id', $intent)->update(['status' => 'applied', 'reason' => 'synthetic_verified', 'applied_at' => now()]);
        RecurringBilling::enroll(DB::table('subscriptions')->where('id', $sub)->first(), DB::table('network_intents')->where('id', $intent)->first());
        DB::table('billing_accounts')->where('subscription_id', $sub)->update(['activated_on' => '2027-01-01']);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $intent]);

        return compact('location', 'sub', 'intent');
    }

    private function product(array $terms = []): array
    {
        return [...['code' => 'synthetic-'.++$this->sequence, 'name' => 'Synthetic service', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 200000, 'download_kbps' => 20000, 'upload_kbps' => 10000, 'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true], ...$terms];
    }

    private function postpaidCompensation(array $f, string $incident, int $amount): array
    {
        $selector = ['scope' => 'subscriptions', 'subscription_ids' => [$f['sub']], 'application' => 'postpaid_reconciliation', 'reconciliation_on' => '2027-01-20'];
        $preview = $this->postJson($f['base'].'/billing/compensations/preview', $selector)->assertOk()
            ->assertJsonPath('data.application', 'postpaid_reconciliation')->assertJsonCount(1, 'data.invoice_targets')->json('data');

        return [...$selector, 'request_id' => (string) Str::uuid(), 'incident_reference' => $incident, 'evidence_reference' => 'synthetic-postpaid-evidence',
            'source' => 'manual', 'outage_minutes' => 30, 'kind' => 'nominal', 'value' => $amount,
            'starts_on' => now('Asia/Jakarta')->toDateString(), 'reason' => 'Approved compensation for early-issued postpaid service',
            'expected_count' => $preview['count'], 'expected_target_hash' => $preview['target_hash'], 'impact_verified' => true, 'cap_to_cycle' => true];
    }

    private function target(array $f, int $price): array
    {
        $product = $this->postJson($f['base'].'/products', $this->product(['monthly_price_idr' => $price]))->assertCreated()->json('data.id');
        $mapping = $this->postJson($f['base'].'/network/mappings', ['nas_id' => $f['nas'], 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-target', 'radius_group' => 'synthetic-target'])->assertCreated()->json('data.id');

        return ['product_id' => $product, 'product_revision' => 1, 'mapping_id' => $mapping];
    }

    private function change(array $f, array $target): array
    {
        $quote = $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes/preview', $target)->assertOk()->json('data');

        return $this->postJson($f['base'].'/subscriptions/'.$f['sub'].'/plan-changes', [...$target, 'request_id' => (string) Str::uuid(),
            'expected_charge_idr' => $quote['quoted_charge_idr'], 'expected_intent_version' => $quote['intent_version'], 'reason' => 'Synthetic approved plan change'])
            ->assertCreated()->json('data');
    }

    private function verifyNetwork(array $f): void
    {
        DB::transaction(function () use ($f): void {
            DB::table('organizations')->where('id', $f['org'])->lockForUpdate()->first();
            $intent = DB::table('network_intents')->where('id', $f['intent'])->first();
            DB::table('network_intents')->where('id', $intent->id)->update(['applied_version' => $intent->version, 'applied_state' => 'enabled', 'applied_at' => now()]);
            // Adapter/online proof is simulated here; the provisioner suite owns live adapter admission.
            SubscriptionChanges::verified(DB::table('network_intents')->where('id', $intent->id)->first());
        });
    }

    private function settleCurrent(array $f): void
    {
        (new RecurringBilling)->run($f['org']);
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->first();
        $this->pay($f, $invoice->id, $invoice->amount_idr);
    }

    private function pay(array $f, string $invoice, int $amount, ?string $excess = null): string
    {
        return $this->postJson($f['base'].'/payments/verify', ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'transfer',
            'reference' => 'synthetic-receipt-'.Str::uuid(), 'amount_idr' => $amount, 'confirmed' => true, 'excess_reason' => $excess])->assertCreated()->json('data.id');
    }

    private function correctionBody(string $invoice, array $changes = []): array
    {
        return [...['request_id' => (string) Str::uuid(), 'kind' => 'reversal', 'unallocated_idr' => 0, 'gateway_fee_idr' => 0,
            'items' => [['invoice_id' => $invoice, 'amount_idr' => 50000]], 'evidence_reference' => 'synthetic-correction-'.Str::uuid(),
            'occurred_on' => '2027-01-15', 'recovery_due_on' => '2027-01-20', 'reason' => 'Verified synthetic external funds',
            'external_funds_verified' => true, 'approved' => true], ...$changes];
    }
}
