<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_terminations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('request_id');
            $table->string('status', 24)->default('pending_deprovision');
            $table->uuid('intent_id')->nullable();
            $table->integer('expected_intent_version')->nullable();
            $table->string('reason', 500);
            $table->foreignUuid('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at');
            $table->string('ont_return_status', 24)->default('pending');
            $table->string('ont_return_reference', 120)->nullable();
            $table->timestampTz('ont_return_recorded_at')->nullable();
            $table->foreignUuid('ont_return_recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('terminated_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'subscription_id']);
            $table->unique(['organization_id', 'request_id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'intent_id'])->references(['organization_id', 'id'])->on('network_intents')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE service_terminations ADD CONSTRAINT service_termination_valid CHECK (status IN ('pending_deprovision','terminated') AND ont_return_status IN ('pending','returned','not_applicable') AND ((status = 'pending_deprovision' AND terminated_at IS NULL AND completed_by IS NULL) OR (status = 'terminated' AND terminated_at IS NOT NULL AND completed_by IS NOT NULL)) AND ((intent_id IS NULL AND expected_intent_version IS NULL) OR (intent_id IS NOT NULL AND expected_intent_version > 0)))");
        DB::statement('ALTER TABLE subscriptions DROP CONSTRAINT subscription_activation_valid');
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT subscription_activation_valid CHECK ((status IN ('pending_installation','cancelled','legacy_unbound') AND activated_at IS NULL AND activation_intent_id IS NULL) OR (status = 'active' AND activated_at IS NOT NULL AND activation_intent_id IS NOT NULL) OR (status IN ('terminating','terminated') AND ((activated_at IS NULL AND activation_intent_id IS NULL) OR (activated_at IS NOT NULL AND activation_intent_id IS NOT NULL))))");
    }

    public function down(): void
    {
        if (DB::table('service_terminations')->exists() || DB::table('subscriptions')->whereIn('status', ['terminating', 'terminated'])->exists()) {
            throw new RuntimeException('Termination history exists; restore a verified backup or use a forward migration.');
        }
        Schema::dropIfExists('service_terminations');
        DB::statement('ALTER TABLE subscriptions DROP CONSTRAINT subscription_activation_valid');
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT subscription_activation_valid CHECK ((status IN ('pending_installation','cancelled','legacy_unbound') AND activated_at IS NULL AND activation_intent_id IS NULL) OR (status = 'active' AND activated_at IS NOT NULL AND activation_intent_id IS NOT NULL))");
    }
};
