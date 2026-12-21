<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The existing mapping key includes NAS. A rollback's immutable
        // organization/mapping reference needs this composite tenant key;
        // the domain separately verifies the current intent's NAS and product.
        Schema::table('network_profile_mappings', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id'], 'network_mapping_organization_id_unique');
        });
        Schema::table('subscription_plan_changes', function (Blueprint $table): void {
            $table->uuid('rollback_request_id')->nullable();
            $table->integer('rollback_intent_version')->nullable();
            $table->uuid('rollback_mapping_id')->nullable();
            $table->string('rollback_reason', 500)->nullable();
            $table->timestampTz('rollback_requested_at')->nullable();
            $table->timestampTz('rollback_verified_at')->nullable();
            $table->unique(['organization_id', 'rollback_request_id'], 'plan_change_rollback_request_unique');
            $table->foreign(['organization_id', 'rollback_mapping_id'], 'plan_change_rollback_mapping_fk')
                ->references(['organization_id', 'id'])->on('network_profile_mappings')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE subscription_plan_changes DROP CONSTRAINT plan_change_terms_valid');
        DB::statement("ALTER TABLE subscription_plan_changes ADD CONSTRAINT plan_change_terms_valid CHECK (mode IN ('pay_first','next_bill','next_period') AND direction IN ('upgrade','downgrade','lateral') AND status IN ('awaiting_payment','scheduled','network_pending','rollback_pending','applied','cancelled','review_required') AND period_end > period_start AND scheduled_on >= quoted_on AND recurring_effective_on >= scheduled_on AND quoted_charge_idr BETWEEN 0 AND 1000000000000 AND (actual_charge_idr IS NULL OR actual_charge_idr BETWEEN 0 AND quoted_charge_idr) AND refund_due_idr BETWEEN 0 AND quoted_charge_idr AND (direction = 'upgrade' OR mode = 'next_period'))");
        DB::statement("ALTER TABLE subscription_plan_changes ADD CONSTRAINT plan_change_rollback_valid CHECK (
            (rollback_request_id IS NULL AND rollback_intent_version IS NULL AND rollback_mapping_id IS NULL AND rollback_reason IS NULL AND rollback_requested_at IS NULL AND rollback_verified_at IS NULL AND status <> 'rollback_pending')
            OR (rollback_request_id IS NOT NULL AND intent_version IS NOT NULL AND intent_version > 0 AND rollback_intent_version IS NOT NULL
                AND rollback_intent_version BETWEEN 1 AND 2147483647 AND rollback_intent_version > intent_version AND rollback_mapping_id IS NOT NULL AND rollback_reason IS NOT NULL AND rollback_requested_at IS NOT NULL
                AND ((status IN ('rollback_pending','review_required') AND rollback_verified_at IS NULL) OR (status = 'cancelled' AND rollback_verified_at IS NOT NULL))))");
        DB::statement('DROP INDEX plan_change_pending_unique');
        DB::statement("CREATE UNIQUE INDEX plan_change_pending_unique ON subscription_plan_changes (organization_id, subscription_id) WHERE status IN ('awaiting_payment','scheduled','network_pending','rollback_pending','review_required')");
    }

    public function down(): void
    {
        if (DB::table('subscription_plan_changes')->whereNotNull('rollback_request_id')->exists()) {
            throw new RuntimeException('Preserve verified rollback evidence; use a forward migration or verified restore.');
        }
        DB::statement('ALTER TABLE subscription_plan_changes DROP CONSTRAINT plan_change_rollback_valid');
        DB::statement('ALTER TABLE subscription_plan_changes DROP CONSTRAINT plan_change_terms_valid');
        DB::statement("ALTER TABLE subscription_plan_changes ADD CONSTRAINT plan_change_terms_valid CHECK (mode IN ('pay_first','next_bill','next_period') AND direction IN ('upgrade','downgrade','lateral') AND status IN ('awaiting_payment','scheduled','network_pending','applied','cancelled','review_required') AND period_end > period_start AND scheduled_on >= quoted_on AND recurring_effective_on >= scheduled_on AND quoted_charge_idr BETWEEN 0 AND 1000000000000 AND (actual_charge_idr IS NULL OR actual_charge_idr BETWEEN 0 AND quoted_charge_idr) AND refund_due_idr BETWEEN 0 AND quoted_charge_idr AND (direction = 'upgrade' OR mode = 'next_period'))");
        DB::statement('DROP INDEX plan_change_pending_unique');
        DB::statement("CREATE UNIQUE INDEX plan_change_pending_unique ON subscription_plan_changes (organization_id, subscription_id) WHERE status IN ('awaiting_payment','scheduled','network_pending','review_required')");
        Schema::table('subscription_plan_changes', function (Blueprint $table): void {
            $table->dropForeign('plan_change_rollback_mapping_fk');
            $table->dropUnique('plan_change_rollback_request_unique');
            $table->dropColumn(['rollback_request_id', 'rollback_intent_version', 'rollback_mapping_id', 'rollback_reason', 'rollback_requested_at', 'rollback_verified_at']);
        });
        Schema::table('network_profile_mappings', function (Blueprint $table): void {
            $table->dropUnique('network_mapping_organization_id_unique');
        });
    }
};
