<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_holds', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id']);
        });
        Schema::create('financial_hold_debts', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('hold_id');
            $table->uuid('invoice_id');
            $table->primary(['organization_id', 'hold_id', 'invoice_id']);
            $table->foreign(['organization_id', 'hold_id'])->references(['organization_id', 'id'])->on('service_holds')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });
        // Preserve outstanding legacy hold debt at its original cutoff, not newer invoices.
        DB::statement("INSERT INTO financial_hold_debts (organization_id, hold_id, invoice_id)
            SELECT h.organization_id, h.id, i.id FROM service_holds h JOIN invoices i
            ON i.organization_id = h.organization_id AND i.subscription_id = h.subscription_id
            WHERE h.kind = 'financial' AND h.released_at IS NULL AND i.kind = 'recurring'
            AND i.paid_at IS NULL AND i.waived_at IS NULL AND i.due_on < (h.created_at AT TIME ZONE 'Asia/Jakarta')::date");
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve arrears snapshots; use a forward migration or verified restore.');
    }
};
