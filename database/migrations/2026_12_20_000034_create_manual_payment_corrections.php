<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_corrections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('payment_id');
            $table->uuid('request_id');
            $table->string('kind', 16);
            $table->bigInteger('principal_idr');
            $table->bigInteger('unallocated_idr');
            $table->bigInteger('gateway_fee_idr');
            $table->string('evidence_reference', 120);
            $table->date('occurred_on');
            $table->date('recovery_due_on')->nullable();
            $table->string('reason', 500);
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'request_id']);
            $table->unique(['organization_id', 'evidence_reference']);
            $table->foreign(['organization_id', 'payment_id'])->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE payment_corrections ADD CONSTRAINT payment_correction_valid CHECK (kind IN ('refund','reversal') AND principal_idr BETWEEN 0 AND 50000000000000 AND unallocated_idr BETWEEN 0 AND principal_idr AND gateway_fee_idr BETWEEN 0 AND 1000000000000 AND principal_idr + gateway_fee_idr > 0 AND (kind = 'reversal' OR recovery_due_on IS NULL))");
        Schema::create('payment_correction_items', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('correction_id');
            $table->uuid('invoice_id');
            $table->bigInteger('amount_idr');
            $table->uuid('recovery_invoice_id')->nullable();
            $table->primary(['organization_id', 'correction_id', 'invoice_id'], 'payment_correction_items_pk');
            $table->foreign(['organization_id', 'correction_id'])->references(['organization_id', 'id'])->on('payment_corrections')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['organization_id', 'recovery_invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE payment_correction_items ADD CONSTRAINT payment_correction_item_positive CHECK (amount_idr > 0)');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION madn_payment_correction_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Payment corrections are immutable' USING ERRCODE = '55000';
            END;
            $$;
            CREATE TRIGGER payment_correction_immutable BEFORE UPDATE OR DELETE ON payment_corrections
            FOR EACH ROW EXECUTE FUNCTION madn_payment_correction_immutable();
            CREATE TRIGGER payment_correction_item_immutable BEFORE UPDATE OR DELETE ON payment_correction_items
            FOR EACH ROW EXECUTE FUNCTION madn_payment_correction_immutable();
            SQL);
    }

    public function down(): void
    {
        if (DB::table('payment_corrections')->exists()) {
            throw new RuntimeException('Payment correction history exists; use a forward migration or verified restore.');
        }
        Schema::dropIfExists('payment_correction_items');
        Schema::dropIfExists('payment_corrections');
        DB::statement('DROP FUNCTION madn_payment_correction_immutable()');
    }
};
