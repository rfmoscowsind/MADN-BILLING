<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignUuid('verified_by')->nullable()->change();
            $table->bigInteger('gateway_fee_idr')->default(0);
        });
        DB::statement('ALTER TABLE payments DROP CONSTRAINT manual_payment_valid');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payment_method_valid CHECK (method IN ('cash','transfer','tripay') AND amount_idr BETWEEN 1 AND 50000000000000 AND gateway_fee_idr BETWEEN 0 AND 1000000000000 AND ((method = 'tripay' AND verified_by IS NULL AND customer_id IS NOT NULL) OR (method IN ('cash','transfer') AND verified_by IS NOT NULL AND gateway_fee_idr = 0)))");
        Schema::create('tripay_checkouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('customer_id');
            $table->uuid('request_id');
            $table->string('channel', 24);
            $table->string('provider_reference', 120)->nullable();
            $table->bigInteger('principal_idr');
            $table->bigInteger('fee_customer_idr')->nullable();
            $table->bigInteger('total_idr')->nullable();
            $table->string('pay_code', 100)->nullable();
            $table->string('status', 24);
            $table->string('review_reason', 100)->nullable();
            $table->timestampTz('expires_at');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('payment_id')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'request_id']);
            $table->unique(['organization_id', 'provider_reference']);
            $table->foreign(['organization_id', 'customer_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'payment_id'])->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
            $table->index(['organization_id', 'status', 'created_at']);
        });
        DB::statement("ALTER TABLE tripay_checkouts ADD CONSTRAINT checkout_state_valid CHECK (status IN ('creating','unpaid','paid','exception','expired','failed','review_required') AND principal_idr BETWEEN 1 AND 50000000000000 AND (fee_customer_idr IS NULL OR fee_customer_idr BETWEEN 0 AND 1000000000000) AND (total_idr IS NULL OR total_idr = principal_idr + fee_customer_idr))");
        Schema::create('tripay_checkout_items', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('checkout_id');
            $table->uuid('invoice_id');
            $table->bigInteger('amount_idr');
            $table->primary(['organization_id', 'checkout_id', 'invoice_id'], 'tripay_checkout_items_pk');
            $table->foreign(['organization_id', 'checkout_id'])->references(['organization_id', 'id'])->on('tripay_checkouts')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->index(['organization_id', 'invoice_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('tripay_checkouts')->exists() || DB::table('payments')->where('method', 'tripay')->exists()) {
            throw new RuntimeException('Gateway history exists; use forward migration or verified restore.');
        }
        Schema::dropIfExists('tripay_checkout_items');
        Schema::dropIfExists('tripay_checkouts');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payment_method_valid');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT manual_payment_valid CHECK (method IN ('cash','transfer') AND amount_idr BETWEEN 1 AND 50000000000000)");
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignUuid('verified_by')->nullable(false)->change();
            $table->dropColumn('gateway_fee_idr');
        });
    }
};
