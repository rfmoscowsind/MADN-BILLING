<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->dropUnique(['organization_id', 'payment_id']);
            $table->index(['organization_id', 'payment_id', 'created_at'], 'payment_refunds_payment_history_index');
        });
    }

    public function down(): void
    {
        if (DB::table('payment_refunds')->selectRaw('organization_id, payment_id')
            ->groupBy('organization_id', 'payment_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Multiple refund events exist for a receipt; keep history and use a forward migration.');
        }
        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->dropIndex('payment_refunds_payment_history_index');
            $table->unique(['organization_id', 'payment_id']);
        });
    }
};
