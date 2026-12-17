<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->string('kind', 24);
            $table->date('issued_on');
            $table->date('due_on');
            $table->bigInteger('amount_idr');
            $table->timestampTz('paid_at')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'subscription_id', 'kind']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->index(['organization_id', 'due_on']);
        });
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_installation_only CHECK (kind = 'installation' AND amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on)");

        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('method', 16);
            $table->string('reference', 120);
            $table->bigInteger('amount_idr');
            $table->foreignUuid('verified_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('verified_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'request_id']);
            $table->unique(['organization_id', 'method', 'reference']);
            $table->index(['organization_id', 'verified_at']);
        });
        DB::statement("ALTER TABLE payments ADD CONSTRAINT manual_payment_valid CHECK (method IN ('cash','transfer') AND amount_idr BETWEEN 1 AND 50000000000000)");

        Schema::create('payment_allocations', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('payment_id');
            $table->uuid('invoice_id');
            $table->bigInteger('amount_idr');
            $table->primary(['organization_id', 'invoice_id']);
            $table->foreign(['organization_id', 'payment_id'])->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->index(['organization_id', 'payment_id']);
        });
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT allocation_positive CHECK (amount_idr BETWEEN 1 AND 1000000000000)');
        DB::statement('ALTER TABLE installation_orders DROP CONSTRAINT installation_order_gate_valid');
        DB::statement("ALTER TABLE installation_orders ADD CONSTRAINT installation_order_gate_valid CHECK ((status = 'pending_approval' AND approved_at IS NULL AND cancel_reason IS NULL AND version = 1) OR (status = 'awaiting_installation_payment' AND approved_at IS NOT NULL AND installation_timing = 'before_install' AND cancel_reason IS NULL AND version = 2) OR (status = 'ready_for_provisioning' AND approved_at IS NOT NULL AND cancel_reason IS NULL AND ((installation_timing IN ('free','after_install') AND version = 2) OR (installation_timing = 'before_install' AND version = 3))) OR (status = 'cancelled' AND approved_at IS NULL AND cancel_reason IS NOT NULL AND version = 2))");
    }

    public function down(): void
    {
        // Do not discard a financial ledger on rollback.
        if (DB::table('invoices')->exists() || DB::table('payments')->exists()) {
            throw new RuntimeException('Financial records exist. Restore a verified backup or use a forward migration.');
        }
        DB::statement('ALTER TABLE installation_orders DROP CONSTRAINT installation_order_gate_valid');
        DB::statement("ALTER TABLE installation_orders ADD CONSTRAINT installation_order_gate_valid CHECK ((status = 'pending_approval' AND approved_at IS NULL AND cancel_reason IS NULL AND version = 1) OR (status = 'awaiting_installation_payment' AND approved_at IS NOT NULL AND installation_timing = 'before_install' AND cancel_reason IS NULL AND version = 2) OR (status = 'ready_for_provisioning' AND approved_at IS NOT NULL AND installation_timing IN ('free','after_install') AND cancel_reason IS NULL AND version = 2) OR (status = 'cancelled' AND approved_at IS NULL AND cancel_reason IS NOT NULL AND version = 2))");
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
    }
};
