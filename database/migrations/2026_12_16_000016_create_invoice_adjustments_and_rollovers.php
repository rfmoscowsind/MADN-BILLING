<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->bigInteger('credited_idr')->default(0);
            $table->bigInteger('net_idr')->storedAs('amount_idr - credited_idr');
            $table->timestampTz('waived_at')->nullable();
            $table->integer('schedule_revision')->default(1);
        });
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoice_credit_valid CHECK (credited_idr BETWEEN 0 AND amount_idr AND schedule_revision > 0 AND (kind = \'recurring\' OR credited_idr = 0) AND (waived_at IS NULL OR (paid_at IS NULL AND net_idr = 0)) AND (net_idr > 0 OR paid_at IS NOT NULL OR waived_at IS NOT NULL))');
        DB::statement('DROP INDEX invoices_recurring_unique');
        DB::statement("CREATE UNIQUE INDEX invoices_recurring_unique ON invoices (organization_id, subscription_id, schedule_revision, period_start) WHERE kind = 'recurring'");

        Schema::table('billing_accounts', function (Blueprint $table): void {
            $table->date('charge_from')->nullable();
            $table->integer('schedule_revision')->default(1);
        });
        Schema::table('billing_cycles', function (Blueprint $table): void {
            $table->dropUnique(['organization_id', 'subscription_id', 'period_start']);
            $table->integer('schedule_revision')->default(1);
            $table->date('cutoff_on')->nullable();
            $table->unique(['organization_id', 'subscription_id', 'schedule_revision', 'period_start'], 'billing_cycles_schedule_period_unique');
        });
        DB::statement('ALTER TABLE billing_accounts ADD CONSTRAINT billing_account_revision_valid CHECK (schedule_revision > 0)');
        DB::statement('ALTER TABLE billing_cycles ADD CONSTRAINT billing_cycle_revision_valid CHECK (schedule_revision > 0 AND (cutoff_on IS NULL OR cutoff_on < period_end))');

        Schema::create('billing_rollovers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->date('restored_on');
            $table->timestampTz('created_at');
            $table->timestampTz('processed_at')->nullable();
            $table->unique(['organization_id', 'subscription_id', 'restored_on']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });

        Schema::create('invoice_adjustments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('invoice_id');
            $table->string('kind', 16);
            $table->bigInteger('amount_idr');
            $table->string('reference', 120)->nullable();
            $table->date('returned_on')->nullable();
            $table->string('note', 500);
            $table->jsonb('calculation');
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'reference']);
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE invoice_adjustments ADD CONSTRAINT invoice_adjustment_valid CHECK ((kind = 'refund' AND amount_idr > 0 AND reference IS NOT NULL AND returned_on IS NOT NULL) OR (kind = 'credit' AND amount_idr > 0 AND reference IS NULL AND returned_on IS NULL) OR (kind = 'no_change' AND amount_idr = 0 AND reference IS NULL AND returned_on IS NULL))");

        Schema::table('billing_review_items', function (Blueprint $table): void {
            $table->dropUnique(['organization_id', 'invoice_id', 'reason']);
            $table->timestampTz('resolved_at')->nullable();
            $table->uuid('adjustment_id')->nullable();
            $table->foreign(['organization_id', 'adjustment_id'])->references(['organization_id', 'id'])->on('invoice_adjustments')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX billing_review_open_unique ON billing_review_items (organization_id, invoice_id, reason) WHERE resolved_at IS NULL');
        DB::statement('ALTER TABLE billing_review_items ADD CONSTRAINT billing_review_resolution_valid CHECK ((resolved_at IS NULL AND adjustment_id IS NULL) OR (resolved_at IS NOT NULL AND adjustment_id IS NOT NULL))');
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve invoice corrections and schedule history; use a forward migration or verified restore.');
    }
};
