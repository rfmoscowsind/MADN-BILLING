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
            $table->unique(['organization_id', 'domain_id', 'id'], 'network_intent_domain_id_unique');
        });
        Schema::create('ipv6_pools', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('domain_id');
            $table->string('name', 100);
            $table->ipAddress('network');
            $table->smallInteger('delegation_length');
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'domain_id'])->references(['organization_id', 'id'])->on('routing_domains')->restrictOnDelete();
            $table->unique(['organization_id', 'domain_id', 'id']);
            $table->unique(['organization_id', 'domain_id', 'name']);
        });
        DB::statement('ALTER TABLE ipv6_pools ALTER COLUMN network TYPE cidr USING network::cidr');
        DB::statement("ALTER TABLE ipv6_pools ADD CONSTRAINT ipv6_pool_valid CHECK (family(network) = 6 AND masklen(network) BETWEEN 32 AND 64 AND delegation_length BETWEEN 48 AND 64 AND delegation_length >= masklen(network) AND (network <<= '2000::/3'::cidr OR network <<= 'fc00::/7'::cidr))");
        Schema::create('ipv6_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('domain_id');
            $table->uuid('pool_id');
            $table->uuid('intent_id')->nullable();
            $table->ipAddress('network');
            $table->string('kind', 16);
            $table->string('reason', 250);
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'domain_id', 'pool_id'], 'ipv6_reservation_pool_fk')->references(['organization_id', 'domain_id', 'id'])->on('ipv6_pools')->restrictOnDelete();
            $table->foreign(['organization_id', 'domain_id', 'intent_id'], 'ipv6_reservation_intent_fk')->references(['organization_id', 'domain_id', 'id'])->on('network_intents')->restrictOnDelete();
            $table->unique(['organization_id', 'intent_id']);
            $table->index(['organization_id', 'domain_id']);
        });
        DB::statement('ALTER TABLE ipv6_reservations ALTER COLUMN network TYPE cidr USING network::cidr');
        DB::statement("ALTER TABLE ipv6_reservations ADD CONSTRAINT ipv6_reservation_valid CHECK (family(network) = 6 AND masklen(network) BETWEEN 32 AND 128 AND ((kind = 'delegated' AND intent_id IS NOT NULL AND masklen(network) BETWEEN 48 AND 64) OR (kind = 'excluded' AND intent_id IS NULL)))");
    }

    public function down(): void
    {
        if (DB::table('ipv6_reservations')->exists() || DB::table('ipv6_pools')->exists()) {
            throw new RuntimeException('IPv6 reservations exist. Use a verified backup or forward migration.');
        }
        Schema::dropIfExists('ipv6_reservations');
        Schema::dropIfExists('ipv6_pools');
        Schema::table('network_intents', function (Blueprint $table): void {
            $table->dropUnique('network_intent_domain_id_unique');
        });
    }
};
