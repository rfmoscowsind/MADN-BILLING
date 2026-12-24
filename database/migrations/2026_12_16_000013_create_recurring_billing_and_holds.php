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
            $table->dropUnique(['organization_id', 'subscription_id', 'kind']);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('isolation_eligible_on')->nullable();
        });
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_installation_only');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_period_valid CHECK (amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on AND ((kind = 'installation' AND period_start IS NULL AND period_end IS NULL AND isolation_eligible_on IS NULL) OR (kind = 'recurring' AND period_start IS NOT NULL AND period_end > period_start AND isolation_eligible_on > due_on)))");
        DB::statement("CREATE UNIQUE INDEX invoices_installation_unique ON invoices (organization_id, subscription_id) WHERE kind = 'installation'");
        DB::statement("CREATE UNIQUE INDEX invoices_recurring_unique ON invoices (organization_id, subscription_id, period_start) WHERE kind = 'recurring'");

        Schema::create('billing_accounts', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->integer('anchor_day');
            $table->integer('lead_days');
            $table->integer('grace_days');
            $table->string('rounding', 16);
            $table->string('resume_mode', 24);
            $table->string('first_period', 24);
            $table->date('activated_on');
            $table->date('next_cycle_month');
            $table->boolean('first_cycle')->default(true);
            $table->timestampsTz();
            $table->primary(['organization_id', 'subscription_id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE billing_accounts ADD CONSTRAINT billing_account_terms CHECK (anchor_day BETWEEN 1 AND 31 AND lead_days BETWEEN 0 AND 30 AND grace_days BETWEEN 0 AND 30 AND rounding IN ('floor','half_up') AND resume_mode IN ('fixed_prorata','fixed_free','rolling') AND first_period IN ('prorata','free_until_anchor'))");

        Schema::create('billing_cycles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->bigInteger('amount_idr');
            $table->uuid('invoice_id')->nullable();
            $table->jsonb('calculation');
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'subscription_id', 'period_start']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });

        Schema::create('service_holds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->string('kind', 16);
            $table->string('reason', 500);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('released_at')->nullable();
            $table->foreignUuid('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('release_reason', 500)->nullable();
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE service_holds ADD CONSTRAINT service_hold_kind_valid CHECK (kind IN ('financial','cuti','manual','security'))");
        DB::statement('CREATE UNIQUE INDEX service_hold_open_unique ON service_holds (organization_id, subscription_id, kind) WHERE released_at IS NULL');

        Schema::create('billing_pauses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->date('start_on');
            $table->date('end_on')->nullable();
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE billing_pauses ADD CONSTRAINT billing_pause_dates CHECK (end_on IS NULL OR end_on >= start_on)');
        DB::statement('CREATE UNIQUE INDEX billing_pause_open_unique ON billing_pauses (organization_id, subscription_id) WHERE end_on IS NULL');

        Schema::create('billing_review_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('invoice_id');
            $table->string('reason', 100);
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'invoice_id', 'reason']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Use forward migration or verified restore; preserve recurring ledger.');
    }
};
