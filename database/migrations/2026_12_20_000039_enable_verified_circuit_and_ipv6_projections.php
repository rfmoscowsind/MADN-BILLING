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
            $table->timestampTz('session_not_before')->nullable();
            $table->ipAddress('ipv6_pd_prefix')->nullable();
            $table->timestampTz('ipv6_observed_at')->nullable();
        });
        DB::statement('ALTER TABLE network_intents ALTER COLUMN ipv6_pd_prefix TYPE cidr USING ipv6_pd_prefix::cidr');
        DB::statement('ALTER TABLE network_intents DROP CONSTRAINT intent_address_mode_valid');
        DB::statement("ALTER TABLE network_intents ADD CONSTRAINT intent_address_mode_valid CHECK (
            (access_mode = 'pppoe_fixed' AND ip_address IS NOT NULL AND pppoe_username IS NOT NULL AND dynamic_pool IS NULL AND dynamic_network IS NULL AND mac_address IS NULL AND circuit_id IS NULL)
            OR (access_mode = 'pppoe_dynamic' AND ip_address IS NULL AND pppoe_username IS NOT NULL AND dynamic_pool IS NOT NULL AND dynamic_network IS NOT NULL AND mac_address IS NULL AND circuit_id IS NULL)
            OR (access_mode IN ('ipoe_fixed','static_fixed') AND ip_address IS NOT NULL AND pppoe_username IS NULL AND dynamic_pool IS NULL AND dynamic_network IS NULL AND mac_address IS NOT NULL AND circuit_id IS NOT NULL AND (auth_authority='local' OR (access_mode='ipoe_fixed' AND version=1 AND desired_state='disabled' AND applied_version=0 AND activation_verified_at IS NULL AND installation_confirmed_at IS NULL)))
        )");
        DB::statement("ALTER TABLE network_intents ADD CONSTRAINT intent_ipv6_pd_valid CHECK (ipv6_pd_prefix IS NULL OR (access_mode IN ('pppoe_fixed','pppoe_dynamic') AND family(ipv6_pd_prefix)=6 AND masklen(ipv6_pd_prefix) BETWEEN 48 AND 64))");
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve circuit and IPv6 provisioning history; use a reviewed forward migration or verified restore.');
    }
};
