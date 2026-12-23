<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->string('asset_type', 16);
            $table->string('serial', 120);
            $table->string('label', 160);
            $table->string('condition', 16)->default('new');
            $table->string('state', 16)->default('stock');
            $table->uuid('current_subscription_id')->nullable();
            $table->boolean('loan')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'serial']);
            $table->foreign(['organization_id', 'current_subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->index(['organization_id', 'state', 'asset_type']);
        });
        DB::statement("ALTER TABLE assets ADD CONSTRAINT assets_type_valid CHECK (asset_type IN ('ont','router','other'))");
        DB::statement("ALTER TABLE assets ADD CONSTRAINT assets_condition_valid CHECK (condition IN ('new','good','damaged','faulty'))");
        DB::statement("ALTER TABLE assets ADD CONSTRAINT assets_state_valid CHECK (state IN ('stock','assigned','returned','retired'))");
        DB::statement("ALTER TABLE assets ADD CONSTRAINT assets_assignment_valid CHECK ((state = 'assigned') = (current_subscription_id IS NOT NULL))");

        Schema::create('work_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->string('kind', 20);
            $table->uuid('subscription_id')->nullable();
            $table->uuid('customer_account_id')->nullable();
            $table->uuid('location_id')->nullable();
            $table->string('state', 16)->default('open');
            $table->string('priority', 12)->default('normal');
            $table->uuid('assigned_user_id')->nullable();
            $table->foreign('assigned_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('scheduled_for')->nullable();
            $table->string('summary', 500);
            $table->text('result_note')->nullable();
            $table->jsonb('evidence')->default('[]');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'customer_account_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'location_id'])->references(['organization_id', 'id'])->on('service_locations')->restrictOnDelete();
            $table->index(['organization_id', 'state', 'kind', 'created_at']);
            $table->index(['organization_id', 'assigned_user_id', 'state']);
            $table->index(['organization_id', 'subscription_id', 'state']);
        });
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_kind_valid CHECK (kind IN ('survey','install','maintenance','relocation','retrieval'))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_state_valid CHECK (state IN ('open','assigned','in_progress','waiting','completed','cancelled'))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_priority_valid CHECK (priority IN ('low','normal','high','urgent'))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_completion_valid CHECK ((state = 'completed') = (completed_at IS NOT NULL))");

        Schema::create('work_order_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('work_order_id');
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event', 16);
            $table->string('from_state', 16)->nullable();
            $table->string('to_state', 16)->nullable();
            $table->jsonb('details')->default('{}');
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'work_order_id'])->references(['organization_id', 'id'])->on('work_orders')->restrictOnDelete();
            $table->index(['organization_id', 'work_order_id', 'id']);
        });
        DB::statement("ALTER TABLE work_order_events ADD CONSTRAINT work_order_events_kind_valid CHECK (event IN ('state_change','assign','evidence','note'))");

        Schema::create('asset_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('asset_id');
            $table->string('kind', 16);
            $table->string('from_state', 16)->nullable();
            $table->string('to_state', 16);
            $table->uuid('subscription_id')->nullable();
            $table->uuid('work_order_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->boolean('flagged')->default(false);
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'asset_id'])->references(['organization_id', 'id'])->on('assets')->restrictOnDelete();
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'work_order_id'])->references(['organization_id', 'id'])->on('work_orders')->restrictOnDelete();
            $table->index(['organization_id', 'asset_id', 'created_at']);
        });
        DB::statement("ALTER TABLE asset_movements ADD CONSTRAINT asset_movements_kind_valid CHECK (kind IN ('stock_in','assign','return','relocate','repair','retire'))");
        DB::statement("ALTER TABLE asset_movements ADD CONSTRAINT asset_movements_state_valid CHECK (to_state IN ('stock','assigned','returned','retired') AND (from_state IS NULL OR from_state IN ('stock','assigned','returned','retired')))");
    }

    public function down(): void
    {
        foreach (['asset_movements', 'work_order_events', 'work_orders', 'assets'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Work order and asset history must be preserved; restore a verified backup or migrate forward.');
            }
        }
        Schema::dropIfExists('asset_movements');
        Schema::dropIfExists('work_order_events');
        Schema::dropIfExists('work_orders');
        Schema::dropIfExists('assets');
    }
};
