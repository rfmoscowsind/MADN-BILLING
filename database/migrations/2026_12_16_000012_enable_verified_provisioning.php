<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_intents', function (Blueprint $table): void {
            $table->integer('applied_version')->default(0);
            $table->string('applied_state', 24)->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->timestampTz('installation_confirmed_at')->nullable();
            $table->foreignUuid('installation_confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('installation_note', 500)->nullable();
            $table->string('first_period', 24)->nullable();
            $table->timestampTz('activation_verified_at')->nullable();
        });
        DB::statement('ALTER TABLE network_intents DROP CONSTRAINT intent_plan_only');
        DB::statement("ALTER TABLE network_intents ADD CONSTRAINT intent_state_valid CHECK (family(ip_address) = 4 AND masklen(ip_address) = 32 AND desired_state IN ('disabled','enabled','restricted') AND version > 0 AND applied_version BETWEEN 0 AND version AND auth_authority IN ('local','radius') AND ((applied_version = 0 AND applied_state IS NULL AND applied_at IS NULL) OR (applied_version > 0 AND applied_state IN ('disabled','enabled','restricted') AND applied_at IS NOT NULL)) AND (first_period IS NULL OR first_period IN ('prorata','free_until_anchor')))");
        Schema::create('network_credentials', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('intent_id');
            $table->text('ciphertext');
            $table->primary(['organization_id', 'intent_id']);
            $table->foreign(['organization_id', 'intent_id'])->references(['organization_id', 'id'])->on('network_intents')->restrictOnDelete();
        });
        Schema::table('provisioning_outbox', function (Blueprint $table): void {
            $table->integer('attempts')->default(0);
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('applied_at')->nullable();
        });
        DB::statement('ALTER TABLE provisioning_outbox DROP CONSTRAINT provisioning_plan_only');
        DB::statement("ALTER TABLE provisioning_outbox ADD CONSTRAINT provisioning_state_valid CHECK (version > 0 AND target IN ('mikrotik_local','radius') AND status IN ('blocked','pending','failed','applied','superseded') AND attempts >= 0)");
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->uuid('activation_intent_id')->nullable();
            $table->foreign(['organization_id', 'activation_intent_id'])->references(['organization_id', 'id'])->on('network_intents')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE subscriptions DROP CONSTRAINT subscription_pending_only');
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT subscription_activation_valid CHECK ((status IN ('pending_installation','cancelled') AND activated_at IS NULL AND activation_intent_id IS NULL) OR (status = 'active' AND activated_at IS NOT NULL AND activation_intent_id IS NOT NULL))");
    }

    public function down(): void
    {
        throw new RuntimeException('Use a forward migration or a verified backup; do not erase provisioning history.');
    }
};
