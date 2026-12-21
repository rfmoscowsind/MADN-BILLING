<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installation_cancellations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('order_id');
            $table->uuid('subscription_id');
            $table->uuid('request_id');
            $table->uuid('invoice_id')->nullable();
            $table->uuid('payment_id')->nullable();
            $table->bigInteger('approved_refund_idr');
            $table->bigInteger('installation_cost_idr');
            $table->string('reason', 500);
            $table->foreignUuid('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'request_id']);
            $table->unique(['organization_id', 'order_id']);
            $table->foreign('order_id')->references('id')->on('installation_orders')->restrictOnDelete();
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['organization_id', 'payment_id'])->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE installation_cancellations ADD CONSTRAINT installation_cancellation_amounts_valid CHECK (approved_refund_idr BETWEEN 0 AND 1000000000000 AND installation_cost_idr BETWEEN 0 AND 1000000000000 AND (approved_refund_idr = 0 OR (payment_id IS NOT NULL AND invoice_id IS NOT NULL)))');
        Schema::create('installation_cancellation_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('cancellation_id');
            $table->uuid('payment_id');
            $table->uuid('invoice_id');
            $table->bigInteger('amount_idr');
            $table->string('reference', 120);
            $table->date('returned_on');
            $table->string('reason', 500);
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'reference']);
            $table->foreign(['organization_id', 'cancellation_id'])->references(['organization_id', 'id'])->on('installation_cancellations')->restrictOnDelete();
            $table->foreign(['organization_id', 'payment_id'])->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE installation_cancellation_refunds ADD CONSTRAINT installation_cancellation_refund_positive CHECK (amount_idr BETWEEN 1 AND 1000000000000)');
        DB::statement('ALTER TABLE installation_orders DROP CONSTRAINT installation_order_gate_valid');
        DB::statement("ALTER TABLE installation_orders ADD CONSTRAINT installation_order_gate_valid CHECK ((status = 'pending_approval' AND approved_at IS NULL AND cancel_reason IS NULL AND version = 1) OR (status = 'awaiting_installation_payment' AND approved_at IS NOT NULL AND installation_timing = 'before_install' AND cancel_reason IS NULL AND version = 2) OR (status = 'ready_for_provisioning' AND approved_at IS NOT NULL AND cancel_reason IS NULL AND ((installation_timing IN ('free','after_install') AND version = 2) OR (installation_timing = 'before_install' AND version = 3))) OR (status = 'cancelled' AND cancel_reason IS NOT NULL AND version >= 2))");
    }

    public function down(): void
    {
        if (DB::table('installation_cancellations')->exists()) {
            throw new RuntimeException('Cancellation and refund history must be preserved; restore a verified backup or migrate forward.');
        }
        Schema::dropIfExists('installation_cancellation_refunds');
        Schema::dropIfExists('installation_cancellations');
        DB::statement('ALTER TABLE installation_orders DROP CONSTRAINT installation_order_gate_valid');
        DB::statement("ALTER TABLE installation_orders ADD CONSTRAINT installation_order_gate_valid CHECK ((status = 'pending_approval' AND approved_at IS NULL AND cancel_reason IS NULL AND version = 1) OR (status = 'awaiting_installation_payment' AND approved_at IS NOT NULL AND installation_timing = 'before_install' AND cancel_reason IS NULL AND version = 2) OR (status = 'ready_for_provisioning' AND approved_at IS NOT NULL AND cancel_reason IS NULL AND ((installation_timing IN ('free','after_install') AND version = 2) OR (installation_timing = 'before_install' AND version = 3))) OR (status = 'cancelled' AND approved_at IS NULL AND cancel_reason IS NOT NULL AND version = 2))");
    }
};
