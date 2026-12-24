<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plan_changes', function (Blueprint $table): void {
            $table->string('cancellation_reason', 500)->nullable();
            $table->index(['organization_id', 'subscription_id', 'recurring_effective_on'], 'plan_change_calendar_index');
        });
        Schema::table('payment_corrections', fn (Blueprint $table) => $table->index(['organization_id', 'payment_id'], 'payment_correction_receipt_index'));
        Schema::table('payment_correction_items', fn (Blueprint $table) => $table->index(['organization_id', 'invoice_id'], 'payment_correction_invoice_index'));
        Schema::table('invoice_adjustments', fn (Blueprint $table) => $table->index(['organization_id', 'invoice_id'], 'invoice_adjustment_history_index'));
        Schema::table('compensation_grants', fn (Blueprint $table) => $table->index(['organization_id', 'subscription_id', 'consumed_at'], 'compensation_pending_index'));
    }

    public function down(): void
    {
        if (DB::table('subscription_plan_changes')->whereNotNull('cancellation_reason')->exists()) {
            throw new RuntimeException('Preserve cancellation reasons; use a forward migration or verified restore.');
        }
        Schema::table('subscription_plan_changes', function (Blueprint $table): void {
            $table->dropIndex('plan_change_calendar_index');
            $table->dropColumn('cancellation_reason');
        });
        Schema::table('payment_corrections', fn (Blueprint $table) => $table->dropIndex('payment_correction_receipt_index'));
        Schema::table('payment_correction_items', fn (Blueprint $table) => $table->dropIndex('payment_correction_invoice_index'));
        Schema::table('invoice_adjustments', fn (Blueprint $table) => $table->dropIndex('invoice_adjustment_history_index'));
        Schema::table('compensation_grants', fn (Blueprint $table) => $table->dropIndex('compensation_pending_index'));
    }
};
