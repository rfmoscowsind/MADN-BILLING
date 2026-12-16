<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installation_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->bigInteger('installation_fee_idr');
            $table->string('installation_timing', 16);
            $table->string('override_reason', 500)->nullable();
            $table->string('status', 40)->default('pending_approval');
            $table->integer('version')->default(1);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'subscription_id']);
            $table->foreign(['organization_id', 'subscription_id'], 'installation_orders_subscription_fk')
                ->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->index(['organization_id', 'status', 'created_at']);
        });
        DB::statement("ALTER TABLE installation_orders ADD CONSTRAINT installation_order_terms_valid CHECK (installation_fee_idr BETWEEN 0 AND 1000000000000 AND ((installation_fee_idr = 0 AND installation_timing = 'free') OR (installation_fee_idr > 0 AND installation_timing IN ('before_install', 'after_install'))))");
        DB::statement("ALTER TABLE installation_orders ADD CONSTRAINT installation_order_gate_valid CHECK ((status = 'pending_approval' AND approved_at IS NULL AND cancel_reason IS NULL AND version = 1) OR (status = 'awaiting_installation_payment' AND approved_at IS NOT NULL AND installation_timing = 'before_install' AND cancel_reason IS NULL AND version = 2) OR (status = 'ready_for_provisioning' AND approved_at IS NOT NULL AND installation_timing IN ('free', 'after_install') AND cancel_reason IS NULL AND version = 2) OR (status = 'cancelled' AND approved_at IS NULL AND cancel_reason IS NOT NULL AND version = 2))");
    }

    public function down(): void
    {
        Schema::dropIfExists('installation_orders');
    }
};
