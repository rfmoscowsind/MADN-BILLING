<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BillingExportTest extends TestCase
{
    use DatabaseTransactions;

    private const INVOICE_COLUMNS = ['invoice_id', 'customer_name', 'kind', 'issued_on', 'due_on', 'amount_idr', 'credited_idr', 'net_idr', 'status'];

    private const PAYMENT_COLUMNS = ['payment_id', 'method', 'reference', 'amount_idr', 'gateway_fee_idr', 'unallocated_idr', 'verified_at'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00', 'Asia/Jakarta'));
    }

    public function test_invoice_export_matches_filtered_list_with_fixed_columns_only(): void
    {
        $scope = $this->fixture();
        $foreign = $this->fixture($scope['owner']);
        $this->invoice($scope, '2027-01-09');
        $wanted = $this->invoice($scope, '2027-01-10');
        $this->invoice($scope, '2027-01-11');
        $this->invoice($foreign, '2027-01-10');
        $base = $scope['base'];
        $query = '?status=open&due_from=2027-01-10&due_to=2027-01-10';
        $list = $this->getJson("$base/invoices$query")->assertOk()->assertJsonPath('data.total', 1)->json('data.data');
        $response = $this->get("$base/invoices/export$query", ['Accept' => 'text/csv']);
        $csv = $this->csv($response, 'madn-invoices.csv');
        $this->assertSame(self::INVOICE_COLUMNS, $csv[0]);
        $this->assertCount(2, $csv);
        $this->assertSame(array_column($list, 'id'), array_column(array_slice($csv, 1), 0));
        $this->assertSame([$wanted, 'Pelanggan "CSV", QA', 'legacy_opening', '2027-01-01', '2027-01-10', '100000', '0', '100000', 'open'], $csv[1]);
        $this->assertStringNotContainsString('private-export@example.test', $response->getContent());
        $this->assertStringNotContainsString('+6288000000001', $response->getContent());
        $this->assertStringNotContainsString('Private synthetic address', $response->getContent());
        Http::assertNothingSent();
    }

    public function test_payment_export_uses_the_same_wib_window_and_keeps_summary_unchanged(): void
    {
        $scope = $this->fixture();
        $foreign = $this->fixture($scope['owner']);
        $first = $this->receipt($scope, 'cash', '2027-01-09 17:00:00+00');
        $last = $this->receipt($scope, 'cash', '2027-01-10 16:59:59.499999+00');
        $this->receipt($scope, 'cash', '2027-01-10 17:00:00+00');
        $this->receipt($scope, 'transfer', '2027-01-10 05:00:00+00');
        $this->receipt($foreign, 'cash', '2027-01-10 05:00:00+00');
        $base = $scope['base'];
        $summary = $this->getJson("$base/finance/summary")->assertOk()->json('data');
        $query = '?method=cash&verified_from=2027-01-10&verified_to=2027-01-10';
        $list = $this->getJson("$base/payments$query")->assertOk()->assertJsonPath('data.total', 2)->json('data.data');
        $csv = $this->csv($this->get("$base/payments/export$query", ['Accept' => 'text/csv']), 'madn-payments.csv');
        $this->assertSame(self::PAYMENT_COLUMNS, $csv[0]);
        $this->assertSame([$last, $first], array_column(array_slice($csv, 1), 0));
        $this->assertSame(array_column($list, 'id'), array_column(array_slice($csv, 1), 0));
        $this->assertSame(['100', '0', '100'], array_slice($csv[1], 3, 3));
        $this->assertSame($summary, $this->getJson("$base/finance/summary")->assertOk()->json('data'));
        $this->assertSame(0, DB::table('payment_allocations')->where('organization_id', $scope['organization'])->count());
        $this->assertSame(0, DB::table('audit_events')->where('organization_id', $scope['organization'])->count());
        Http::assertNothingSent();
    }

    public function test_empty_exports_have_headers_and_pagination_or_invalid_filters_are_rejected(): void
    {
        $scope = $this->fixture();
        $base = $scope['base'];
        foreach (['invoices' => self::INVOICE_COLUMNS, 'payments' => self::PAYMENT_COLUMNS] as $resource => $columns) {
            $rows = $this->csv($this->get("$base/$resource/export", ['Accept' => 'text/csv']), 'madn-'.$resource.'.csv');
            $this->assertSame([$columns], $rows);
            foreach (['page=1', 'page=', 'page%5B%5D=1'] as $query) {
                $this->getJson("$base/$resource/export?$query")->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['page']]]);
            }
        }
        $this->getJson("$base/invoices/export?status=overdue")->assertUnprocessable();
        $this->getJson("$base/invoices/export?due_from=2027-01-11&due_to=2027-01-10")->assertUnprocessable();
        $this->getJson("$base/payments/export?method=card")->assertUnprocessable();
        $this->getJson("$base/payments/export?verified_from=2027-01-11&verified_to=2027-01-10")->assertUnprocessable();
    }

    public function test_exports_require_the_matching_read_permission_and_organization_scope(): void
    {
        $scope = $this->fixture();
        $foreign = $this->fixture($scope['owner']);
        $reader = $this->user('+6286200003002');
        $member = DB::table('organization_memberships')->insertGetId([
            'organization_id' => $scope['organization'], 'user_id' => $reader->id, 'is_owner' => false,
        ]);
        $role = DB::table('organization_roles')->insertGetId([
            'organization_id' => $scope['organization'], 'name' => 'Export reader', 'permissions' => json_encode(['billing.read']),
        ]);
        DB::table('membership_roles')->insert(['organization_id' => $scope['organization'], 'membership_id' => $member, 'role_id' => $role]);
        $this->actingAs($reader)->withSession(['auth_version' => $reader->auth_version, 'mfa_authenticated' => false]);
        $base = $scope['base'];
        $this->get("$base/invoices/export", ['Accept' => 'text/csv'])->assertOk();
        $this->getJson("$base/payments/export")->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['payments.read'])]);
        $this->get("$base/payments/export", ['Accept' => 'text/csv'])->assertOk();
        $this->getJson("$base/invoices/export")->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['billing.read', 'payments.read'])]);
        $this->get("$base/invoices/export", ['Accept' => 'text/csv'])->assertOk();
        $this->get("$base/payments/export", ['Accept' => 'text/csv'])->assertOk();
        $this->getJson($foreign['base'].'/invoices/export')->assertNotFound();
        $this->getJson($foreign['base'].'/payments/export')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_csv_text_is_literal_and_normalization_never_changes_source_records(): void
    {
        $scope = $this->fixture();
        $this->invoice($scope, '2027-01-10');
        $payment = $this->receipt($scope, 'transfer', '2027-01-10 05:00:00+00');
        $base = $scope['base'];
        foreach ([
            ['=1+1', "'=1+1"], [' +SUM(1,2)', "' +SUM(1,2)"],
            ["\t@cmd", "' @cmd"], ["\r\n-1", "'  -1"],
            ["\u{FEFF}=1+1", "'\u{FEFF}=1+1"], ["\u{00A0}=1", "'\u{00A0}=1"],
            ["ordinary\tname", 'ordinary name'], ['Pelanggan "QA", Selatan', 'Pelanggan "QA", Selatan'],
        ] as [$source, $safe]) {
            DB::table('customer_accounts')->where('id', $scope['customer'])->update(['name' => $source]);
            DB::table('payments')->where('id', $payment)->update(['reference' => $source]);
            $invoiceCsv = $this->csv($this->get("$base/invoices/export", ['Accept' => 'text/csv']), 'madn-invoices.csv');
            $paymentCsv = $this->csv($this->get("$base/payments/export", ['Accept' => 'text/csv']), 'madn-payments.csv');
            $this->assertSame($safe, $invoiceCsv[1][1]);
            $this->assertSame($safe, $paymentCsv[1][2]);
            $this->assertSame('100000', $invoiceCsv[1][5]);
            $this->assertSame('100', $paymentCsv[1][3]);
            $this->assertSame($source, DB::table('customer_accounts')->where('id', $scope['customer'])->value('name'));
            $this->assertSame($source, DB::table('payments')->where('id', $payment)->value('reference'));
        }
        Http::assertNothingSent();
    }

    #[DataProvider('exportResources')]
    public function test_export_cap_rejects_overflow_and_accepts_exactly_ten_thousand(string $resource): void
    {
        $scope = $this->fixture();
        $rows = [];
        $last = null;
        for ($index = 0; $index < 10001; $index++) {
            $last = (string) Str::uuid();
            $rows[] = $resource === 'invoices' ? $this->invoiceRow($scope, $last, '2027-01-10')
                : $this->receiptRow($scope, $last, 'cash', '2027-01-10 05:00:00+00');
            if (count($rows) === 500) {
                DB::table($resource)->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table($resource)->insert($rows);
        }
        $path = $scope['base'].'/'.$resource.'/export';
        $overflow = $this->getJson($path)->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['export']]]);
        $this->assertStringContainsString('no-store', (string) $overflow->headers->get('Cache-Control'));
        $filter = $resource === 'invoices' ? '?due_from=2027-01-11' : '?method=transfer';
        $this->assertCount(1, $this->csv($this->get($path.$filter, ['Accept' => 'text/csv']), 'madn-'.$resource.'.csv'));
        DB::table($resource)->where('organization_id', $scope['organization'])->where('id', $last)->delete();
        $csv = $this->csv($this->get($path, ['Accept' => 'text/csv']), 'madn-'.$resource.'.csv');
        $this->assertCount(10001, $csv);
        $this->assertCount(10000, array_unique(array_column(array_slice($csv, 1), 0)));
        $this->assertSame(10000, DB::table($resource)->where('organization_id', $scope['organization'])->count());
        Http::assertNothingSent();
    }

    public static function exportResources(): array
    {
        return [['invoices'], ['payments']];
    }

    private function csv(TestResponse $response, string $filename): array
    {
        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $content = $response->getContent();
        $this->assertFalse(str_starts_with($content, "\xEF\xBB\xBF"));
        $withoutEndings = str_replace("\r\n", '', $content);
        $this->assertStringNotContainsString("\r", $withoutEndings);
        $this->assertStringNotContainsString("\n", $withoutEndings);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    private function fixture(?User $owner = null): array
    {
        $owner ??= $this->user('+6286200003001');
        $organization = DB::table('organizations')->insertGetId(['name' => 'Synthetic export', 'slug' => 'export-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $organization, 'user_id' => $owner->id, 'is_owner' => true]);
        $customer = (string) Str::uuid();
        DB::table('customer_accounts')->insert([
            'id' => $customer, 'organization_id' => $organization, 'name' => 'Pelanggan "CSV", QA', 'segment' => 'residential',
            'phone' => '+6288000000001', 'email' => 'private-export@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $location = (string) Str::uuid();
        DB::table('service_locations')->insert([
            'id' => $location, 'organization_id' => $organization, 'customer_id' => $customer, 'label' => 'Synthetic export location',
            'address' => 'Private synthetic address', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $product, 'organization_id' => $organization, 'code' => 'csv-'.bin2hex(random_bytes(5)),
            'current_revision' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_revisions')->insert([
            'organization_id' => $organization, 'product_id' => $product, 'revision' => 1, 'name' => 'Synthetic export plan',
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
        $this->actingAs($owner)->withSession(['auth_version' => $owner->auth_version, 'mfa_authenticated' => false]);

        return ['owner' => $owner, 'organization' => $organization, 'customer' => $customer, 'subscription' => $subscription, 'base' => "/api/v1/organizations/$organization"];
    }

    private function invoice(array $scope, string $due): string
    {
        $id = (string) Str::uuid();
        DB::table('invoices')->insert($this->invoiceRow($scope, $id, $due));

        return $id;
    }

    private function invoiceRow(array $scope, string $id, string $due): array
    {
        return [
            'id' => $id, 'organization_id' => $scope['organization'], 'subscription_id' => $scope['subscription'],
            'kind' => 'legacy_opening', 'issued_on' => '2027-01-01', 'due_on' => $due,
            'amount_idr' => 100000, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function receipt(array $scope, string $method, string $verified): string
    {
        $id = (string) Str::uuid();
        DB::table('payments')->insert($this->receiptRow($scope, $id, $method, $verified));

        return $id;
    }

    private function receiptRow(array $scope, string $id, string $method, string $verified): array
    {
        return [
            'id' => $id, 'organization_id' => $scope['organization'], 'request_id' => (string) Str::uuid(),
            'customer_id' => $scope['customer'], 'method' => $method, 'reference' => 'csv-'.$id,
            'amount_idr' => 100, 'unallocated_idr' => 100, 'exception_reason' => 'Synthetic export fixture',
            'verified_by' => $scope['owner']->id, 'verified_at' => $verified,
        ];
    }

    private function user(string $phone): User
    {
        $user = User::create(['name' => 'Synthetic export reader', 'phone' => $phone, 'password' => Hash::make('synthetic-export-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }
}
