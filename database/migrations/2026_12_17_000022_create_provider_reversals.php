<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_period_valid');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_period_valid CHECK (amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on AND ((kind IN ('installation','legacy_opening','reversal_recovery') AND period_start IS NULL AND period_end IS NULL AND isolation_eligible_on IS NULL) OR (kind = 'recurring' AND period_start IS NOT NULL AND period_end > period_start AND isolation_eligible_on > due_on)))");
        DB::statement('ALTER TABLE tripay_checkouts DROP CONSTRAINT checkout_state_valid');
        DB::statement("ALTER TABLE tripay_checkouts ADD CONSTRAINT checkout_state_valid CHECK (status IN ('creating','unpaid','paid','exception','expired','failed','review_required','reversed') AND principal_idr BETWEEN 1 AND 50000000000000 AND (fee_customer_idr IS NULL OR fee_customer_idr BETWEEN 0 AND 1000000000000) AND (total_idr IS NULL OR total_idr = principal_idr + fee_customer_idr))");
        Schema::create('tripay_reversals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('checkout_id');
            $table->uuid('payment_id');
            $table->bigInteger('principal_idr');
            $table->bigInteger('unallocated_idr');
            $table->string('evidence_reference', 120);
            $table->date('reversed_on');
            $table->date('replacement_due_on')->nullable();
            $table->string('note', 500);
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'checkout_id']);
            $table->unique(['organization_id', 'payment_id']);
            $table->unique(['organization_id', 'evidence_reference']);
            $table->foreign(['organization_id', 'checkout_id'])->references(['organization_id', 'id'])->on('tripay_checkouts')->restrictOnDelete();
            $table->foreign(['organization_id', 'payment_id'])->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE tripay_reversals ADD CONSTRAINT reversal_principal_valid CHECK (principal_idr BETWEEN 1 AND 50000000000000 AND unallocated_idr BETWEEN 0 AND principal_idr AND ((unallocated_idr = principal_idr AND replacement_due_on IS NULL) OR (unallocated_idr = 0 AND replacement_due_on IS NOT NULL)))');
        Schema::create('tripay_reversal_items', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('reversal_id');
            $table->uuid('original_invoice_id');
            $table->uuid('replacement_invoice_id');
            $table->primary(['organization_id', 'original_invoice_id'], 'reversal_original_pk');
            $table->unique(['organization_id', 'replacement_invoice_id'], 'reversal_replacement_unique');
            $table->foreign(['organization_id', 'reversal_id'])->references(['organization_id', 'id'])->on('tripay_reversals')->restrictOnDelete();
            $table->foreign(['organization_id', 'original_invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['organization_id', 'replacement_invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('tripay_reversals')->exists() || DB::table('invoices')->where('kind', 'reversal_recovery')->exists()) {
            throw new RuntimeException('Reversal accounting history exists; use a forward migration or verified restore.');
        }
        Schema::dropIfExists('tripay_reversal_items');
        Schema::dropIfExists('tripay_reversals');
        DB::statement('ALTER TABLE tripay_checkouts DROP CONSTRAINT checkout_state_valid');
        DB::statement("ALTER TABLE tripay_checkouts ADD CONSTRAINT checkout_state_valid CHECK (status IN ('creating','unpaid','paid','exception','expired','failed','review_required') AND principal_idr BETWEEN 1 AND 50000000000000 AND (fee_customer_idr IS NULL OR fee_customer_idr BETWEEN 0 AND 1000000000000) AND (total_idr IS NULL OR total_idr = principal_idr + fee_customer_idr))");
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_period_valid');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_period_valid CHECK (amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on AND ((kind IN ('installation','legacy_opening') AND period_start IS NULL AND period_end IS NULL AND isolation_eligible_on IS NULL) OR (kind = 'recurring' AND period_start IS NOT NULL AND period_end > period_start AND isolation_eligible_on > due_on)))");
    }
};
