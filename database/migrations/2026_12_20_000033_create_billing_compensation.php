<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compensation_policies', function (Blueprint $table): void {
            $table->foreignId('organization_id')->primary()->constrained()->restrictOnDelete();
            $table->boolean('automatic_enabled')->default(false);
            $table->integer('minimum_minutes')->nullable();
            $table->string('kind', 16)->nullable();
            $table->bigInteger('value')->nullable();
            $table->string('detection_verified_reference', 120)->nullable();
            $table->integer('version')->default(1);
            $table->uuid('updated_by');
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE compensation_policies ADD CONSTRAINT compensation_policy_valid CHECK (version > 0 AND (NOT automatic_enabled OR (minimum_minutes > 0 AND kind IN ('nominal','percent_bps','free_days') AND value > 0 AND detection_verified_reference IS NOT NULL)))");
        Schema::create('compensation_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('incident_reference', 120);
            $table->string('evidence_reference', 120);
            $table->string('source', 24);
            $table->integer('outage_minutes');
            $table->string('scope', 16);
            $table->jsonb('selector');
            $table->string('kind', 16);
            $table->bigInteger('value');
            $table->date('starts_on');
            $table->string('reason', 500);
            $table->foreignUuid('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'request_id']);
        });
        DB::statement("ALTER TABLE compensation_batches ADD CONSTRAINT compensation_batch_valid CHECK (source IN ('manual','verified_automatic') AND outage_minutes > 0 AND scope IN ('subscriptions','customer','area','pon','odp') AND ((kind = 'nominal' AND value BETWEEN 1 AND 1000000000000) OR (kind = 'percent_bps' AND value BETWEEN 1 AND 10000) OR (kind = 'free_days' AND value BETWEEN 1 AND 366)))");
        Schema::create('compensation_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('batch_id');
            $table->uuid('subscription_id');
            $table->string('incident_reference', 120);
            $table->timestampTz('consumed_at')->nullable();
            $table->uuid('cycle_id')->nullable();
            $table->bigInteger('applied_idr')->nullable();
            $table->unique(['organization_id', 'subscription_id', 'incident_reference'], 'compensation_service_incident_unique');
            $table->foreign(['organization_id', 'batch_id'])->references(['organization_id', 'id'])->on('compensation_batches')->restrictOnDelete();
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE compensation_grants ADD CONSTRAINT compensation_grant_valid CHECK ((consumed_at IS NULL AND cycle_id IS NULL AND applied_idr IS NULL) OR (consumed_at IS NOT NULL AND cycle_id IS NOT NULL AND applied_idr > 0))');
    }

    public function down(): void
    {
        if (DB::table('compensation_batches')->exists() || DB::table('compensation_policies')->exists()) {
            throw new RuntimeException('Compensation decisions exist; preserve them with a forward migration or verified restore.');
        }
        Schema::dropIfExists('compensation_grants');
        Schema::dropIfExists('compensation_batches');
        Schema::dropIfExists('compensation_policies');
    }
};
