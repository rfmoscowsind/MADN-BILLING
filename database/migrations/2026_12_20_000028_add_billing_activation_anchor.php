<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_policies', function (Blueprint $table): void {
            $table->string('anchor_mode', 16)->default('configured');
        });
        DB::statement("ALTER TABLE billing_policies ADD CONSTRAINT billing_policy_anchor_mode_valid CHECK (anchor_mode IN ('configured','activation_day'))");
        Schema::table('billing_accounts', function (Blueprint $table): void {
            // Historical provenance is unknown; do not infer it from a matching day.
            $table->string('anchor_source', 24)->nullable();
        });
        DB::statement("ALTER TABLE billing_accounts ADD CONSTRAINT billing_account_anchor_source_valid CHECK (anchor_source IS NULL OR anchor_source IN ('configured','activation_day','customer_override'))");
    }

    public function down(): void
    {
        if (DB::table('billing_policies')->where('anchor_mode', 'activation_day')->exists()
            || DB::table('billing_accounts')->where('anchor_source', 'activation_day')->exists()) {
            throw new RuntimeException('Preserve activation-derived billing calendars and policies; use a forward migration or verified restore.');
        }
        DB::statement('ALTER TABLE billing_accounts DROP CONSTRAINT billing_account_anchor_source_valid');
        Schema::table('billing_accounts', function (Blueprint $table): void {
            $table->dropColumn('anchor_source');
        });
        DB::statement('ALTER TABLE billing_policies DROP CONSTRAINT billing_policy_anchor_mode_valid');
        Schema::table('billing_policies', function (Blueprint $table): void {
            $table->dropColumn('anchor_mode');
        });
    }
};
