<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_policies', function (Blueprint $table): void {
            $table->foreignId('organization_id')->primary()->constrained()->restrictOnDelete();
            $table->integer('anchor_day');
            $table->integer('lead_days')->default(7);
            $table->integer('grace_days')->default(3);
            $table->string('rounding', 16);
            $table->string('resume_mode', 24);
            $table->integer('version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE billing_policies ADD CONSTRAINT billing_policy_valid CHECK (anchor_day BETWEEN 1 AND 31 AND lead_days BETWEEN 0 AND 30 AND grace_days BETWEEN 0 AND 30 AND rounding IN ('floor','half_up') AND resume_mode IN ('fixed_prorata','fixed_free') AND version > 0)");

        Schema::create('customer_billing_overrides', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('customer_id');
            $table->integer('anchor_day')->nullable();
            $table->string('resume_mode', 24)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();
            $table->primary(['organization_id', 'customer_id']);
            $table->foreign(['organization_id', 'customer_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE customer_billing_overrides ADD CONSTRAINT customer_billing_override_valid CHECK ((anchor_day IS NULL OR anchor_day BETWEEN 1 AND 31) AND (resume_mode IS NULL OR resume_mode IN ('fixed_prorata','fixed_free','rolling')) AND version > 0)");

        Schema::table('payments', function (Blueprint $table): void {
            $table->uuid('customer_id')->nullable();
            $table->bigInteger('unallocated_idr')->default(0);
            $table->string('exception_reason', 500)->nullable();
            $table->foreign(['organization_id', 'customer_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payment_exception_valid CHECK (unallocated_idr BETWEEN 0 AND amount_idr AND ((unallocated_idr = 0 AND exception_reason IS NULL) OR (unallocated_idr > 0 AND exception_reason IS NOT NULL AND customer_id IS NOT NULL)))');

        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('payment_id');
            $table->bigInteger('amount_idr');
            $table->string('reference', 120);
            $table->string('reason', 500);
            $table->date('returned_on');
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'payment_id'])->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
            $table->unique(['organization_id', 'payment_id']);
            $table->unique(['organization_id', 'reference']);
        });
        DB::statement('ALTER TABLE payment_refunds ADD CONSTRAINT refund_positive CHECK (amount_idr > 0)');
    }

    public function down(): void
    {
        if (DB::table('billing_policies')->exists() || DB::table('customer_billing_overrides')->exists()
            || DB::table('payment_refunds')->exists() || DB::table('payments')->whereNotNull('customer_id')->exists()) {
            throw new RuntimeException('Billing policy or receipt history exists. Use a forward migration or verified restore.');
        }
        Schema::dropIfExists('payment_refunds');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payment_exception_valid');
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign(['organization_id', 'customer_id']);
            $table->dropColumn(['customer_id', 'unallocated_idr', 'exception_reason']);
        });
        Schema::dropIfExists('customer_billing_overrides');
        Schema::dropIfExists('billing_policies');
    }
};
