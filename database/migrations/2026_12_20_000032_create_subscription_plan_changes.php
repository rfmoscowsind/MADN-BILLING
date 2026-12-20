<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_revisions', function (Blueprint $table): void {
            $table->string('resume_mode', 24)->nullable();
            $table->string('postpaid_issuance', 16)->nullable();
            $table->string('upgrade_mode', 24)->default('pay_first');
        });
        DB::statement("ALTER TABLE product_revisions ADD CONSTRAINT product_billing_overrides_valid CHECK ((resume_mode IS NULL OR resume_mode IN ('fixed_prorata','fixed_free','rolling')) AND (postpaid_issuance IS NULL OR postpaid_issuance IN ('earned','lead')) AND upgrade_mode IN ('pay_first','next_bill','next_period'))");
        DB::statement('ALTER TABLE billing_policies DROP CONSTRAINT billing_policy_valid');
        DB::statement("ALTER TABLE billing_policies ADD CONSTRAINT billing_policy_valid CHECK (anchor_day BETWEEN 1 AND 31 AND lead_days BETWEEN 0 AND 30 AND grace_days BETWEEN 0 AND 30 AND rounding IN ('floor','half_up') AND resume_mode IN ('fixed_prorata','fixed_free','rolling') AND version > 0)");
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_period_valid');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_period_valid CHECK (amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on AND ((kind IN ('installation','legacy_opening','reversal_recovery','plan_change','manual_recovery') AND period_start IS NULL AND period_end IS NULL AND isolation_eligible_on IS NULL) OR (kind = 'recurring' AND period_start IS NOT NULL AND period_end > period_start AND isolation_eligible_on > due_on)))");
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_credit_valid');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_credit_valid CHECK (credited_idr BETWEEN 0 AND amount_idr AND schedule_revision > 0 AND (kind IN ('recurring','installation','plan_change') OR credited_idr = 0) AND (waived_at IS NULL OR (paid_at IS NULL AND net_idr = 0)) AND (net_idr > 0 OR paid_at IS NOT NULL OR waived_at IS NOT NULL))");

        Schema::create('subscription_plan_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('request_id');
            $table->uuid('intent_id');
            $table->uuid('from_product_id');
            $table->integer('from_product_revision');
            $table->uuid('product_id');
            $table->integer('product_revision');
            $table->uuid('mapping_id');
            $table->string('mode', 24);
            $table->string('direction', 16);
            $table->string('status', 24);
            $table->date('quoted_on');
            $table->date('period_start');
            $table->date('period_end');
            $table->date('scheduled_on');
            $table->date('recurring_effective_on');
            $table->bigInteger('quoted_charge_idr');
            $table->bigInteger('actual_charge_idr')->nullable();
            $table->bigInteger('refund_due_idr')->default(0);
            $table->uuid('invoice_id')->nullable();
            $table->integer('intent_version')->nullable();
            $table->date('applied_on')->nullable();
            $table->jsonb('quote');
            $table->string('reason', 500);
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'request_id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'intent_id'])->references(['organization_id', 'id'])->on('network_intents')->restrictOnDelete();
            $table->foreign(['organization_id', 'from_product_id', 'from_product_revision'], 'plan_change_source_revision_fk')->references(['organization_id', 'product_id', 'revision'])->on('product_revisions')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_id', 'product_revision'], 'plan_change_target_revision_fk')->references(['organization_id', 'product_id', 'revision'])->on('product_revisions')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->index(['organization_id', 'status', 'scheduled_on']);
        });
        DB::statement("ALTER TABLE subscription_plan_changes ADD CONSTRAINT plan_change_terms_valid CHECK (mode IN ('pay_first','next_bill','next_period') AND direction IN ('upgrade','downgrade','lateral') AND status IN ('awaiting_payment','scheduled','network_pending','applied','cancelled','review_required') AND period_end > period_start AND scheduled_on >= quoted_on AND recurring_effective_on >= scheduled_on AND quoted_charge_idr BETWEEN 0 AND 1000000000000 AND (actual_charge_idr IS NULL OR actual_charge_idr BETWEEN 0 AND quoted_charge_idr) AND refund_due_idr BETWEEN 0 AND quoted_charge_idr AND (direction = 'upgrade' OR mode = 'next_period'))");
        DB::statement("CREATE UNIQUE INDEX plan_change_pending_unique ON subscription_plan_changes (organization_id, subscription_id) WHERE status IN ('awaiting_payment','scheduled','network_pending','review_required')");
    }

    public function down(): void
    {
        if (DB::table('subscription_plan_changes')->exists() || DB::table('invoices')->whereIn('kind', ['plan_change', 'manual_recovery'])->exists()
            || DB::table('product_revisions')->whereNotNull('resume_mode')->orWhereNotNull('postpaid_issuance')->orWhere('upgrade_mode', '<>', 'pay_first')->exists()
            || DB::table('billing_policies')->where('resume_mode', 'rolling')->exists()) {
            throw new RuntimeException('Preserve plan changes and explicit billing policies; use a forward migration or verified restore.');
        }
        Schema::dropIfExists('subscription_plan_changes');
        DB::statement('ALTER TABLE product_revisions DROP CONSTRAINT product_billing_overrides_valid');
        Schema::table('product_revisions', function (Blueprint $table): void {
            $table->dropColumn(['resume_mode', 'postpaid_issuance', 'upgrade_mode']);
        });
        DB::statement('ALTER TABLE billing_policies DROP CONSTRAINT billing_policy_valid');
        DB::statement("ALTER TABLE billing_policies ADD CONSTRAINT billing_policy_valid CHECK (anchor_day BETWEEN 1 AND 31 AND lead_days BETWEEN 0 AND 30 AND grace_days BETWEEN 0 AND 30 AND rounding IN ('floor','half_up') AND resume_mode IN ('fixed_prorata','fixed_free') AND version > 0)");
        // Compatible wider invoice constraints retain lifecycle correction support.
    }
};
