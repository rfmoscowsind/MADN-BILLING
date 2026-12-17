<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('routing_domains', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'name']);
        });

        Schema::create('nas_devices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('domain_id');
            $table->string('name', 100);
            $table->string('auth_authority', 16);
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'domain_id'])->references(['organization_id', 'id'])->on('routing_domains')->restrictOnDelete();
            $table->unique(['organization_id', 'name']);
            $table->unique(['organization_id', 'domain_id', 'id']);
            $table->unique(['organization_id', 'id']);
        });
        DB::statement("ALTER TABLE nas_devices ADD CONSTRAINT nas_authority_valid CHECK (auth_authority IN ('local', 'radius'))");

        Schema::create('ip_pools', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('domain_id');
            $table->string('name', 100);
            $table->ipAddress('network');
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'domain_id'])->references(['organization_id', 'id'])->on('routing_domains')->restrictOnDelete();
            $table->unique(['organization_id', 'domain_id', 'name']);
            $table->unique(['organization_id', 'domain_id', 'id']);
        });
        DB::statement('ALTER TABLE ip_pools ALTER COLUMN network TYPE cidr USING network::cidr');
        DB::statement('ALTER TABLE ip_pools ADD CONSTRAINT pool_ipv4_valid CHECK (family(network) = 4 AND masklen(network) BETWEEN 8 AND 30)');

        Schema::create('network_profile_mappings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('nas_id');
            $table->uuid('product_id');
            $table->integer('product_revision');
            $table->string('local_profile', 100);
            $table->string('radius_group', 100);
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'nas_id'])->references(['organization_id', 'id'])->on('nas_devices')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_id', 'product_revision'], 'network_mapping_revision_fk')
                ->references(['organization_id', 'product_id', 'revision'])->on('product_revisions')->restrictOnDelete();
            $table->unique(['organization_id', 'nas_id', 'product_id', 'product_revision'], 'network_mapping_unique');
            $table->unique(['organization_id', 'nas_id', 'id'], 'network_mapping_nas_unique');
        });

        Schema::create('network_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('domain_id');
            $table->uuid('nas_id');
            $table->uuid('pool_id');
            $table->uuid('mapping_id');
            $table->ipAddress('ip_address');
            $table->string('pppoe_username', 64);
            $table->string('auth_authority', 16);
            $table->integer('version')->default(1);
            $table->string('desired_state', 24)->default('disabled');
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'domain_id', 'nas_id'], 'network_intent_nas_fk')
                ->references(['organization_id', 'domain_id', 'id'])->on('nas_devices')->restrictOnDelete();
            $table->foreign(['organization_id', 'domain_id', 'pool_id'], 'network_intent_pool_fk')
                ->references(['organization_id', 'domain_id', 'id'])->on('ip_pools')->restrictOnDelete();
            $table->foreign(['organization_id', 'nas_id', 'mapping_id'], 'network_intent_mapping_fk')
                ->references(['organization_id', 'nas_id', 'id'])->on('network_profile_mappings')->restrictOnDelete();
            $table->unique(['organization_id', 'subscription_id']);
            $table->unique(['organization_id', 'domain_id', 'ip_address'], 'network_intent_reserved_ip_unique');
            $table->unique(['organization_id', 'pppoe_username']);
            $table->unique(['organization_id', 'id']);
        });
        DB::statement("ALTER TABLE network_intents ADD CONSTRAINT intent_plan_only CHECK (family(ip_address) = 4 AND masklen(ip_address) = 32 AND desired_state = 'disabled' AND version = 1 AND auth_authority IN ('local', 'radius'))");

        Schema::create('provisioning_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('intent_id');
            $table->integer('version');
            $table->string('target', 16);
            $table->string('status', 24)->default('blocked');
            $table->string('reason', 100)->default('adapter_not_verified');
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'intent_id'])->references(['organization_id', 'id'])->on('network_intents')->restrictOnDelete();
            $table->unique(['organization_id', 'intent_id', 'version', 'target'], 'provisioning_intent_version_target_unique');
        });
        DB::statement("ALTER TABLE provisioning_outbox ADD CONSTRAINT provisioning_plan_only CHECK (version = 1 AND target IN ('mikrotik_local', 'radius') AND status = 'blocked')");
    }

    public function down(): void
    {
        if (DB::table('network_intents')->exists()) {
            throw new RuntimeException('Network reservations exist. Use a verified backup or forward migration.');
        }
        Schema::dropIfExists('provisioning_outbox');
        Schema::dropIfExists('network_intents');
        Schema::dropIfExists('network_profile_mappings');
        Schema::dropIfExists('ip_pools');
        Schema::dropIfExists('nas_devices');
        Schema::dropIfExists('routing_domains');
    }
};
