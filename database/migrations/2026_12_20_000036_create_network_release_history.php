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
            $table->timestampTz('released_at')->nullable();
            $table->uuid('release_reference')->nullable();
            $table->dropUnique('network_intent_reserved_ip_unique');
            $table->dropUnique('network_intent_mac_unique');
            $table->dropUnique('network_intent_circuit_unique');
        });
        DB::statement('CREATE UNIQUE INDEX network_intent_reserved_ip_unique ON network_intents (organization_id,domain_id,ip_address) WHERE released_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX network_intent_mac_unique ON network_intents (organization_id,domain_id,mac_address) WHERE released_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX network_intent_circuit_unique ON network_intents (organization_id,nas_id,circuit_id) WHERE released_at IS NULL');
        DB::statement("ALTER TABLE network_intents ADD CONSTRAINT released_intent_disabled CHECK ((released_at IS NULL AND release_reference IS NULL) OR (released_at IS NOT NULL AND release_reference IS NOT NULL AND desired_state='disabled' AND ((applied_state='disabled' AND applied_version=version) OR (version=1 AND applied_version=0 AND applied_state IS NULL AND activation_verified_at IS NULL))))");
        Schema::table('ipv6_reservations', function (Blueprint $table): void {
            $table->timestampTz('released_at')->nullable();
            $table->uuid('release_reference')->nullable();
        });
        DB::statement("ALTER TABLE ipv6_reservations ADD CONSTRAINT ipv6_release_valid CHECK ((released_at IS NULL AND release_reference IS NULL) OR (kind='delegated' AND released_at IS NOT NULL AND release_reference IS NOT NULL))");
        Schema::create('network_release_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('intent_id');
            $table->integer('intent_version');
            $table->uuid('termination_id');
            $table->foreignUuid('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->jsonb('released_resources');
            $table->timestampTz('verified_at');
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'intent_id'])->references(['organization_id', 'id'])->on('network_intents')->restrictOnDelete();
            $table->unique(['organization_id', 'intent_id']);
            $table->unique(['organization_id', 'termination_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('network_release_events')->exists()) {
            throw new RuntimeException('Released addresses may have been reassigned. Preserve history with a forward migration or verified restore.');
        }
        Schema::dropIfExists('network_release_events');
        DB::statement('ALTER TABLE ipv6_reservations DROP CONSTRAINT ipv6_release_valid');
        Schema::table('ipv6_reservations', fn (Blueprint $table) => $table->dropColumn(['released_at', 'release_reference']));
        DB::statement('ALTER TABLE network_intents DROP CONSTRAINT released_intent_disabled');
        foreach (['network_intent_reserved_ip_unique', 'network_intent_mac_unique', 'network_intent_circuit_unique'] as $index) {
            DB::statement('DROP INDEX '.$index);
        }
        Schema::table('network_intents', function (Blueprint $table): void {
            $table->dropColumn(['released_at', 'release_reference']);
            $table->unique(['organization_id', 'domain_id', 'ip_address'], 'network_intent_reserved_ip_unique');
            $table->unique(['organization_id', 'domain_id', 'mac_address'], 'network_intent_mac_unique');
            $table->unique(['organization_id', 'nas_id', 'circuit_id'], 'network_intent_circuit_unique');
        });
    }
};
