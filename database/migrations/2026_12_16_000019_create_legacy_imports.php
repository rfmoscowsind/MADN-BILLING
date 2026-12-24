<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE subscriptions DROP CONSTRAINT subscription_activation_valid');
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT subscription_activation_valid CHECK ((status IN ('pending_installation','cancelled','legacy_unbound') AND activated_at IS NULL AND activation_intent_id IS NULL) OR (status = 'active' AND activated_at IS NOT NULL AND activation_intent_id IS NOT NULL))");
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_period_valid');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_period_valid CHECK (amount_idr BETWEEN 1 AND 1000000000000 AND due_on >= issued_on AND ((kind IN ('installation','legacy_opening') AND period_start IS NULL AND period_end IS NULL AND isolation_eligible_on IS NULL) OR (kind = 'recurring' AND period_start IS NOT NULL AND period_end > period_start AND isolation_eligible_on > due_on)))");

        Schema::create('legacy_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('source', 80);
            $table->date('cutoff_on');
            $table->string('digest', 64);
            $table->jsonb('payload');
            $table->jsonb('totals');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->foreignUuid('committed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('committed_at')->nullable();
            $table->string('commit_note', 500)->nullable();
            $table->unique(['organization_id', 'request_id']);
            $table->unique(['organization_id', 'id']);
        });
        DB::statement('ALTER TABLE legacy_imports ADD CONSTRAINT legacy_commit_valid CHECK ((committed_at IS NULL AND committed_by IS NULL AND commit_note IS NULL) OR (committed_at IS NOT NULL AND committed_by IS NOT NULL AND commit_note IS NOT NULL))');

        Schema::create('legacy_import_keys', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('import_id');
            $table->string('source', 80);
            $table->string('kind', 16);
            $table->string('external_id', 120);
            $table->uuid('entity_id');
            $table->primary(['organization_id', 'source', 'kind', 'external_id'], 'legacy_source_key_pk');
            $table->unique(['organization_id', 'kind', 'entity_id'], 'legacy_entity_unique');
            $table->foreign(['organization_id', 'import_id'])->references(['organization_id', 'id'])->on('legacy_imports')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE legacy_import_keys ADD CONSTRAINT legacy_key_kind_valid CHECK (kind IN ('customer','location','subscription','invoice'))");
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve imported ledger and source keys; use forward migration or verified restore.');
    }
};
