<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TelemetryRetentionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_presets_are_versioned_and_do_not_purge_or_change_other_histories(): void
    {
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $user = User::create(['name' => 'Synthetic retention', 'phone' => '+6286700000002', 'password' => Hash::make('synthetic-long-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic retention', 'slug' => 'retention-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
        $path = "/api/v1/organizations/$org/telemetry/retention";
        $this->getJson($path)->assertOk()->assertJsonPath('data.preset', 'standard')->assertJsonPath('data.raw_days', 30)
            ->assertJsonPath('data.minute_days', 90)->assertJsonPath('data.hour_months', 12)->assertJsonPath('data.day_years', 2)->assertJsonPath('data.automatic_purge', false);
        $this->putJson($path, ['preset' => 'hemat', 'expected_version' => 0, 'reason' => 'Synthetic capacity policy'])->assertOk()
            ->assertJsonPath('data.raw_days', 7)->assertJsonPath('data.version', 1);
        $this->putJson($path, ['preset' => 'extended', 'expected_version' => 0, 'reason' => 'Stale edit'])->assertConflict();
        $this->putJson($path, ['preset' => 'extended', 'expected_version' => 1, 'reason' => 'Synthetic extended policy'])->assertOk()
            ->assertJsonPath('data.day_years', 5)->assertJsonPath('data.version', 2);
        $this->putJson($path, ['preset' => 'unbounded', 'expected_version' => 2, 'reason' => 'Invalid'])->assertUnprocessable();
        $this->getJson('/api/v1/organizations/'.($org + 1000).'/telemetry/retention')->assertNotFound();
        $this->assertSame(2, DB::table('audit_events')->where('event', 'telemetry.retention_configured')->count());
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('payments', 0);
    }
}
