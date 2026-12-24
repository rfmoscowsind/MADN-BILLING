<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booster_products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 160);
            $table->integer('download_kbps');
            $table->integer('upload_kbps');
            $table->bigInteger('price_idr');
            $table->integer('duration_hours');
            $table->boolean('available')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'code']);
        });
        DB::statement("ALTER TABLE booster_products ADD CONSTRAINT booster_product_terms_valid CHECK (code ~ '^[a-z0-9][a-z0-9-]{1,39}$' AND download_kbps BETWEEN 1 AND 10000000 AND upload_kbps BETWEEN 1 AND 10000000 AND price_idr BETWEEN 1 AND 1000000000000 AND duration_hours BETWEEN 1 AND 744)");

        Schema::create('booster_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('booster_product_id');
            $table->uuid('customer_account_id');
            $table->uuid('request_id');
            $table->string('status', 24)->default('awaiting_payment');
            $table->bigInteger('price_idr');
            $table->integer('duration_hours');
            $table->integer('download_kbps');
            $table->integer('upload_kbps');
            $table->uuid('invoice_id')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'request_id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'booster_product_id'])->references(['organization_id', 'id'])->on('booster_products')->restrictOnDelete();
            $table->foreign(['organization_id', 'customer_account_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->index(['organization_id', 'subscription_id', 'status'], 'booster_orders_subscription_status');
        });
        DB::statement("ALTER TABLE booster_orders ADD CONSTRAINT booster_order_status_valid CHECK (status IN ('awaiting_payment','active','expired','cancelled') AND ((status IN ('active','expired') AND paid_at IS NOT NULL AND starts_at IS NOT NULL AND expires_at IS NOT NULL AND expires_at > starts_at) OR (status IN ('awaiting_payment','cancelled') AND paid_at IS NULL AND starts_at IS NULL AND expires_at IS NULL)))");

        Schema::create('diagnostic_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('customer_account_id');
            $table->uuid('portal_binding_id');
            $table->foreignUuid('reported_by')->constrained('users')->restrictOnDelete();
            $table->string('network_path', 16);
            $table->string('ssid', 64)->nullable();
            $table->integer('signal_dbm')->nullable();
            $table->string('speedtest_direction', 8)->nullable();
            $table->bigInteger('speedtest_bytes')->nullable();
            $table->integer('speedtest_duration_ms')->nullable();
            $table->decimal('speedtest_mbps', 10, 3)->nullable();
            $table->string('notes', 500)->nullable();
            $table->jsonb('cpe_optics')->nullable();
            $table->string('cpe_optics_reason', 120)->nullable();
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'customer_account_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->foreign('portal_binding_id')->references('id')->on('customer_portal_bindings')->restrictOnDelete();
            $table->index(['organization_id', 'subscription_id', 'created_at'], 'diagnostic_reports_subscription_index');
        });
        DB::statement("ALTER TABLE diagnostic_reports ADD CONSTRAINT diagnostic_report_observations_valid CHECK (network_path IN ('wifi','cellular') AND (signal_dbm IS NULL OR signal_dbm BETWEEN -120 AND 0) AND ((speedtest_bytes IS NULL AND speedtest_duration_ms IS NULL AND speedtest_direction IS NULL AND speedtest_mbps IS NULL) OR (speedtest_bytes BETWEEN 1 AND 1000000000 AND speedtest_duration_ms BETWEEN 100 AND 120000 AND speedtest_direction IN ('download','upload') AND speedtest_mbps BETWEEN 0 AND 100000)))");

        // Booster invoices are one-off collections with no service period.
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_period_valid');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_period_valid CHECK (amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on AND ((kind IN ('installation','legacy_opening','reversal_recovery','plan_change','manual_recovery','booster') AND period_start IS NULL AND period_end IS NULL AND isolation_eligible_on IS NULL) OR (kind = 'recurring' AND period_start IS NOT NULL AND period_end > period_start AND isolation_eligible_on > due_on)))");
    }

    public function down(): void
    {
        foreach (['booster_orders', 'diagnostic_reports', 'booster_products'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Booster/diagnostic records exist. Preserve them with a forward migration or a verified restore.');
            }
        }
        if (DB::table('invoices')->where('kind', 'booster')->exists()) {
            throw new RuntimeException('Booster invoices exist. Preserve them with a forward migration or a verified restore.');
        }
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_period_valid');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_period_valid CHECK (amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on AND ((kind IN ('installation','legacy_opening','reversal_recovery','plan_change','manual_recovery') AND period_start IS NULL AND period_end IS NULL AND isolation_eligible_on IS NULL) OR (kind = 'recurring' AND period_start IS NOT NULL AND period_end > period_start AND isolation_eligible_on > due_on)))");
        Schema::dropIfExists('diagnostic_reports');
        Schema::dropIfExists('booster_orders');
        Schema::dropIfExists('booster_products');
    }
};
