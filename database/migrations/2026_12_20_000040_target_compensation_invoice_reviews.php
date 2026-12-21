<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compensation_grants', function (Blueprint $table): void {
            $table->uuid('target_invoice_id')->nullable();
            $table->foreign(['organization_id', 'target_invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });
        DB::statement('CREATE INDEX compensation_invoice_review ON compensation_grants (organization_id, target_invoice_id) WHERE target_invoice_id IS NOT NULL');
        DB::statement('ALTER TABLE compensation_grants DROP CONSTRAINT compensation_grant_valid');
        DB::statement('ALTER TABLE compensation_grants ADD CONSTRAINT compensation_grant_valid CHECK ((consumed_at IS NULL AND cycle_id IS NULL AND applied_idr IS NULL) OR (consumed_at IS NOT NULL AND cycle_id IS NOT NULL AND (applied_idr > 0 OR (target_invoice_id IS NOT NULL AND applied_idr = 0))))');
    }

    public function down(): void
    {
        if (DB::table('compensation_grants')->whereNotNull('target_invoice_id')->exists()) {
            throw new RuntimeException('Compensation invoice reviews exist; preserve their evidence with a forward migration or verified restore.');
        }
        DB::statement('ALTER TABLE compensation_grants DROP CONSTRAINT compensation_grant_valid');
        DB::statement('ALTER TABLE compensation_grants ADD CONSTRAINT compensation_grant_valid CHECK ((consumed_at IS NULL AND cycle_id IS NULL AND applied_idr IS NULL) OR (consumed_at IS NOT NULL AND cycle_id IS NOT NULL AND applied_idr > 0))');
        Schema::table('compensation_grants', function (Blueprint $table): void {
            $table->dropForeign(['organization_id', 'target_invoice_id']);
            $table->dropColumn('target_invoice_id');
        });
    }
};
