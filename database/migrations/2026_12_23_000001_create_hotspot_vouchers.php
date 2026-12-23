<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('nas_id')->nullable();
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('mode', 16);
            $table->unsignedInteger('rate_kbps');
            $table->unsignedInteger('quota_mb')->nullable();
            $table->unsignedInteger('validity_minutes');
            $table->unsignedBigInteger('price_idr');
            $table->boolean('available')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'nas_id'])->references(['organization_id', 'id'])->on('nas_devices')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE voucher_products ADD CONSTRAINT voucher_product_valid CHECK (mode IN ('accumulated', 'continuous') AND rate_kbps BETWEEN 1 AND 10000000 AND (quota_mb IS NULL OR quota_mb BETWEEN 1 AND 1000000000) AND validity_minutes BETWEEN 1 AND 525600 AND price_idr BETWEEN 0 AND 1000000000000)");

        Schema::create('vouchers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('voucher_product_id');
            $table->string('code', 40);
            $table->uuid('batch_id')->nullable();
            $table->string('state', 16)->default('issued');
            $table->timestampTz('redeemed_at')->nullable();
            $table->string('redeemed_client_ref', 200)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'voucher_product_id'])->references(['organization_id', 'id'])->on('voucher_products')->restrictOnDelete();
            $table->index(['organization_id', 'state', 'voucher_product_id']);
        });
        DB::statement("ALTER TABLE vouchers ADD CONSTRAINT voucher_state_valid CHECK (state IN ('issued', 'redeemed', 'expired', 'revoked') AND ((state = 'issued' AND redeemed_at IS NULL AND redeemed_client_ref IS NULL) OR state <> 'issued'))");

        Schema::create('voucher_redemptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('voucher_id')->nullable();
            $table->uuid('voucher_product_id')->nullable();
            $table->boolean('trial')->default(false);
            $table->string('client_ref', 200);
            $table->uuid('nas_id')->nullable();
            $table->string('state', 16)->default('active');
            $table->timestampTz('started_at');
            $table->timestampTz('last_seen_at');
            $table->unsignedInteger('consumed_seconds')->default(0);
            $table->unsignedBigInteger('consumed_bytes')->default(0);
            $table->timestampTz('cooldown_until')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'voucher_id'])->references(['organization_id', 'id'])->on('vouchers')->restrictOnDelete();
            $table->foreign(['organization_id', 'voucher_product_id'])->references(['organization_id', 'id'])->on('voucher_products')->restrictOnDelete();
            $table->foreign(['organization_id', 'nas_id'])->references(['organization_id', 'id'])->on('nas_devices')->restrictOnDelete();
            $table->index(['organization_id', 'client_ref', 'trial', 'cooldown_until']);
            $table->index(['organization_id', 'trial', 'state', 'nas_id']);
        });
        DB::statement("ALTER TABLE voucher_redemptions ADD CONSTRAINT voucher_redemption_valid CHECK (state IN ('active', 'expired', 'exhausted', 'revoked') AND ((trial = true AND voucher_id IS NULL AND voucher_product_id IS NULL AND cooldown_until IS NOT NULL) OR (trial = false AND voucher_id IS NOT NULL AND voucher_product_id IS NOT NULL AND cooldown_until IS NULL)))");

        Schema::create('trial_policies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('duration_minutes')->default(10);
            $table->unsignedInteger('quota_mb')->default(500);
            $table->unsignedInteger('rate_kbps')->default(10000);
            $table->unsignedInteger('cooldown_hours')->default(24);
            $table->unsignedInteger('pool_rate_kbps')->default(50000);
            $table->boolean('enabled')->default(false);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE trial_policies ADD CONSTRAINT trial_policy_values_valid CHECK (duration_minutes BETWEEN 1 AND 1440 AND quota_mb BETWEEN 1 AND 1000000 AND rate_kbps BETWEEN 1 AND 10000000 AND cooldown_hours BETWEEN 1 AND 8760 AND pool_rate_kbps BETWEEN 1 AND 100000000)');
    }

    public function down(): void
    {
        foreach (['voucher_redemptions', 'vouchers', 'voucher_products', 'trial_policies'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Hotspot voucher and redemption history must be preserved; restore a verified backup or migrate forward.');
            }
        }
        Schema::dropIfExists('voucher_redemptions');
        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('voucher_products');
        Schema::dropIfExists('trial_policies');
    }
};
