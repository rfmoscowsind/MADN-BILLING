<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BillingListFilterTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00', 'Asia/Jakarta'));
    }

    public function test_payment_dates_use_inclusive_wib_days_and_preserve_all_time_summary(): void
    {
        $scope = $this->fixture();
        $foreign = $this->fixture($scope['owner']);
        $this->receipt($scope, 'cash', '2027-01-09 16:59:59+00');
        $first = $this->receipt($scope, 'cash', '2027-01-09 17:00:00+00');
        $last = $this->receipt($scope, 'cash', '2027-01-10 16:59:59.499999+00');
        $this->receipt($scope, 'cash', '2027-01-10 17:00:00+00');
        $transfer = $this->receipt($scope, 'transfer', '2027-01-10 05:00:00+00');
        $gateway = $this->receipt($scope, 'tripay', '2027-01-10 09:00:00+00');
        $this->receipt($foreign, 'cash', '2027-01-10 09:00:00+00');
        $base = $scope['base'];
        $summary = $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.received_idr', 600)->json('data');
        $rows = $this->getJson("$base/payments?method=cash&verified_from=2027-01-10&verified_to=2027-01-10")
            ->assertOk()->assertJsonPath('data.total', 2)->json('data.data');
        $this->assertSame([$last, $first], array_column($rows, 'id'));
        $allMethods = $this->getJson("$base/payments?verified_from=2027-01-10&verified_to=2027-01-10")
            ->assertOk()->assertJsonPath('data.total', 4)->json('data.data');
        $this->assertEqualsCanonicalizing([$first, $last, $transfer, $gateway], array_column($allMethods, 'id'));
        $this->getJson("$base/payments?method=tripay")->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $gateway);
        $this->getJson("$base/payments?verified_from=2027-01-10")->assertOk()->assertJsonPath('data.total', 5);
        $this->getJson("$base/payments?verified_to=2027-01-10")->assertOk()->assertJsonPath('data.total', 5);
        $this->getJson("$base/payments")->assertOk()->assertJsonPath('data.total', 6)->assertJsonPath('data.per_page', 50);
        $this->getJson("$base/payments?method=&verified_from=&verified_to=")->assertOk()->assertJsonPath('data.total', 6);
        $this->assertSame($summary, $this->getJson("$base/finance/summary")->assertOk()->json('data'));
        $this->assertSame(0, DB::table('payment_allocations')->where('organization_id', $scope['organization'])->count());
        Http::assertNothingSent();
    }

    public function test_payment_pagination_retains_filters_and_stable_order(): void
    {
        $scope = $this->fixture();
        $ids = [];
        for ($index = 0; $index < 51; $index++) {
            $ids[] = $this->receipt($scope, 'transfer', '2027-01-10 04:00:00+00');
        }
        $this->receipt($scope, 'cash', '2027-01-10 04:00:00+00');
        $this->receipt($scope, 'transfer', '2027-01-11 04:00:00+00');
        sort($ids);
        $path = $scope['base'].'/payments?method=transfer&verified_from=2027-01-10&verified_to=2027-01-10';
        $first = $this->getJson($path)->assertOk()->assertJsonPath('data.total', 51)->assertJsonCount(50, 'data.data')->json('data');
        parse_str((string) parse_url($first['next_page_url'], PHP_URL_QUERY), $query);
        $this->assertEqualsCanonicalizing(['method', 'verified_from', 'verified_to', 'page'], array_keys($query));
        $this->assertSame('transfer', $query['method']);
        $this->assertSame('2027-01-10', $query['verified_from']);
        $this->assertSame('2027-01-10', $query['verified_to']);
        $this->assertSame('2', $query['page']);
        $second = $this->getJson($path.'&page=2')->assertOk()->assertJsonPath('data.total', 51)->assertJsonCount(1, 'data.data')->json('data.data');
        $this->assertSame($ids, [...array_column($first['data'], 'id'), ...array_column($second, 'id')]);
    }

    public function test_invoice_due_window_composes_with_status_without_ledger_changes(): void
    {
        $scope = $this->fixture();
        $foreign = $this->fixture($scope['owner']);
        $this->invoice($scope, '2027-01-09');
        $lower = $this->invoice($scope, '2027-01-10');
        $paid = $this->invoice($scope, '2027-01-10');
        $upper = $this->invoice($scope, '2027-01-12');
        $this->invoice($scope, '2027-01-13');
        $this->invoice($foreign, '2027-01-10');
        $base = $scope['base'];
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$paid], 'method' => 'cash',
            'reference' => 'synthetic-list-filter-payment', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertCreated();
        $before = DB::table('invoices')->where('organization_id', $scope['organization'])->orderBy('id')->get()->toJson();
        $data = $this->getJson("$base/invoices?status=open&due_from=2027-01-10&due_to=2027-01-12")
            ->assertOk()->assertJsonPath('data.total', 2)->json('data');
        $this->assertEqualsCanonicalizing([$lower, $upper], array_column($data['data'], 'id'));
        parse_str((string) parse_url($data['first_page_url'], PHP_URL_QUERY), $query);
        $this->assertSame('open', $query['status']);
        $this->assertSame('2027-01-10', $query['due_from']);
        $this->assertSame('2027-01-12', $query['due_to']);
        $this->getJson("$base/invoices?due_from=2027-01-10&due_to=2027-01-12")->assertOk()->assertJsonPath('data.total', 3);
        $this->getJson("$base/invoices?status=paid&due_from=2027-01-10&due_to=2027-01-10")
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $paid);
        $this->getJson("$base/invoices?status=waived&due_from=2027-01-10")->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson("$base/invoices?due_from=2027-01-12")->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson("$base/invoices?due_to=2027-01-09")->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson("$base/invoices")->assertOk()->assertJsonPath('data.total', 5)->assertJsonPath('data.per_page', 50);
        $this->assertSame($before, DB::table('invoices')->where('organization_id', $scope['organization'])->orderBy('id')->get()->toJson());
        $this->assertSame(1, DB::table('payment_allocations')->where('organization_id', $scope['organization'])->count());
        Http::assertNothingSent();
    }

    public function test_filters_validate_dates_and_preserve_independent_read_permissions(): void
    {
        $scope = $this->fixture();
        $foreign = $this->fixture($scope['owner']);
        $base = $scope['base'];
        foreach ([
            'payments?method=card', 'payments?verified_from=2027-02-30', 'payments?verified_to=0000-01-01',
            'payments?verified_from=2027-01-11&verified_to=2027-01-10',
            'invoices?status=overdue', 'invoices?due_from=2027-02-30', 'invoices?due_to=0000-01-01',
            'invoices?due_from=2027-01-11&due_to=2027-01-10',
        ] as $path) {
            $this->getJson("$base/$path")->assertUnprocessable();
        }
        $reader = $this->user('+6286200002802');
        $member = DB::table('organization_memberships')->insertGetId([
            'organization_id' => $scope['organization'], 'user_id' => $reader->id, 'is_owner' => false,
        ]);
        $role = DB::table('organization_roles')->insertGetId([
            'organization_id' => $scope['organization'], 'name' => 'List reader', 'permissions' => json_encode(['billing.read']),
        ]);
        DB::table('membership_roles')->insert(['organization_id' => $scope['organization'], 'membership_id' => $member, 'role_id' => $role]);
        $this->signIn($reader);
        $this->getJson("$base/payments?method=cash&verified_to=2027-01-10")->assertForbidden();
        $this->getJson("$base/invoices?status=open&due_to=2027-01-10")->assertOk();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['payments.read'])]);
        $this->getJson("$base/payments?method=cash&verified_to=2027-01-10")->assertOk();
        $this->getJson("$base/invoices?status=open&due_to=2027-01-10")->assertForbidden();
        $this->getJson($foreign['base'].'/payments?method=cash')->assertNotFound();
        $this->getJson($foreign['base'].'/invoices?status=open')->assertNotFound();
        Http::assertNothingSent();
    }

    private function fixture(?User $owner = null): array
    {
        $owner ??= $this->user('+6286200002801');
        $organization = DB::table('organizations')->insertGetId(['name' => 'Synthetic list filters', 'slug' => 'filters-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $organization, 'user_id' => $owner->id, 'is_owner' => true]);
        $customer = (string) Str::uuid();
        DB::table('customer_accounts')->insert([
            'id' => $customer, 'organization_id' => $organization, 'name' => 'Synthetic filter customer', 'segment' => 'residential',
            'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $location = (string) Str::uuid();
        DB::table('service_locations')->insert([
            'id' => $location, 'organization_id' => $organization, 'customer_id' => $customer, 'label' => 'Synthetic location',
            'address' => 'Synthetic QA only', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $product, 'organization_id' => $organization, 'code' => 'filter-'.bin2hex(random_bytes(5)),
            'current_revision' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_revisions')->insert([
            'organization_id' => $organization, 'product_id' => $product, 'revision' => 1, 'name' => 'Synthetic filter plan',
            'billing_mode' => 'prepaid', 'access_type' => 'pppoe', 'monthly_price_idr' => 100000,
            'download_kbps' => 10000, 'upload_kbps' => 5000, 'installation_fee_idr' => 0,
            'installation_timing' => 'free', 'available' => true, 'created_at' => now(),
        ]);
        $subscription = (string) Str::uuid();
        DB::table('subscriptions')->insert([
            'id' => $subscription, 'organization_id' => $organization, 'customer_id' => $customer, 'location_id' => $location,
            'product_id' => $product, 'product_revision' => 1, 'request_id' => (string) Str::uuid(), 'status' => 'legacy_unbound',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->signIn($owner);

        return ['owner' => $owner, 'organization' => $organization, 'customer' => $customer, 'subscription' => $subscription, 'base' => "/api/v1/organizations/$organization"];
    }

    private function receipt(array $scope, string $method, string $verifiedAt): string
    {
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id, 'organization_id' => $scope['organization'], 'request_id' => (string) Str::uuid(),
            'customer_id' => $scope['customer'], 'method' => $method, 'reference' => 'filter-'.$id,
            'amount_idr' => 100, 'unallocated_idr' => 100, 'exception_reason' => 'Synthetic list fixture',
            'verified_by' => $method === 'tripay' ? null : $scope['owner']->id, 'verified_at' => $verifiedAt,
        ]);

        return $id;
    }

    private function invoice(array $scope, string $dueOn): string
    {
        $id = (string) Str::uuid();
        DB::table('invoices')->insert([
            'id' => $id, 'organization_id' => $scope['organization'], 'subscription_id' => $scope['subscription'],
            'kind' => 'legacy_opening', 'issued_on' => '2027-01-01', 'due_on' => $dueOn, 'amount_idr' => 100000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function user(string $phone): User
    {
        $user = User::create(['name' => 'Synthetic list reader', 'phone' => $phone, 'password' => Hash::make('synthetic-filter-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }
}
