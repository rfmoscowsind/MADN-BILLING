<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_pools', function (Blueprint $table): void {
            $table->string('allocation_mode', 16)->default('fixed');
            $table->uuid('dynamic_nas_id')->nullable();
            $table->string('external_pool_name', 100)->nullable();
            $table->foreign(['organization_id', 'domain_id', 'dynamic_nas_id'], 'dynamic_pool_nas_fk')
                ->references(['organization_id', 'domain_id', 'id'])->on('nas_devices')->restrictOnDelete();
            $table->unique(['organization_id', 'dynamic_nas_id', 'external_pool_name'], 'dynamic_pool_name_unique');
        });
        DB::statement("ALTER TABLE ip_pools ADD CONSTRAINT pool_mode_valid CHECK ((allocation_mode = 'fixed' AND dynamic_nas_id IS NULL AND external_pool_name IS NULL) OR (allocation_mode = 'dynamic_pppoe' AND dynamic_nas_id IS NOT NULL AND external_pool_name IS NOT NULL))");

        Schema::table('network_intents', function (Blueprint $table): void {
            $table->ipAddress('ip_address')->nullable()->change();
            $table->string('pppoe_username', 64)->nullable()->change();
            $table->string('access_mode', 24)->default('pppoe_fixed');
            $table->string('dynamic_pool', 100)->nullable();
            $table->string('dynamic_network', 18)->nullable();
            $table->string('mac_address', 17)->nullable();
            $table->string('circuit_id', 120)->nullable();
            $table->unique(['organization_id', 'domain_id', 'mac_address'], 'network_intent_mac_unique');
            $table->unique(['organization_id', 'nas_id', 'circuit_id'], 'network_intent_circuit_unique');
        });
        DB::statement("ALTER TABLE network_intents ADD CONSTRAINT intent_address_mode_valid CHECK (
            (access_mode = 'pppoe_fixed' AND ip_address IS NOT NULL AND pppoe_username IS NOT NULL AND dynamic_pool IS NULL AND dynamic_network IS NULL AND mac_address IS NULL AND circuit_id IS NULL)
            OR (access_mode = 'pppoe_dynamic' AND ip_address IS NULL AND pppoe_username IS NOT NULL AND dynamic_pool IS NOT NULL AND dynamic_network IS NOT NULL AND mac_address IS NULL AND circuit_id IS NULL)
            OR (access_mode = 'ipoe_fixed' AND ip_address IS NOT NULL AND pppoe_username IS NULL AND dynamic_pool IS NULL AND dynamic_network IS NULL AND mac_address IS NOT NULL AND circuit_id IS NOT NULL AND version = 1 AND desired_state = 'disabled' AND applied_version = 0 AND activation_verified_at IS NULL AND installation_confirmed_at IS NULL)
        )");
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve allocations; use a forward migration or verified restore.');
    }
};
