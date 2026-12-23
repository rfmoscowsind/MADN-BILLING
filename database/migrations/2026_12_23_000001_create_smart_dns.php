<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dns_resolvers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('endpoint', 255);
            $table->string('role', 16);
            $table->boolean('enabled')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'name']);
        });
        DB::statement("ALTER TABLE dns_resolvers ADD CONSTRAINT dns_resolver_role_valid CHECK (role IN ('primary','secondary'))");

        Schema::create('dns_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('subscription_id');
            $table->string('mode', 32);
            $table->boolean('enabled')->default(true);
            $table->integer('version')->default(1);
            $table->text('source_identity');
            $table->integer('synced_version')->nullable();
            $table->string('sync_state', 16)->default('pending');
            $table->timestampTz('last_synced_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'subscription_id']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE dns_profiles ADD CONSTRAINT dns_profile_mode_valid CHECK (mode IN ('nonblocking_forwarding','adblock','security_adblock','security_only','nonblocking_recursion'))");
        DB::statement("ALTER TABLE dns_profiles ADD CONSTRAINT dns_profile_sync_state_valid CHECK (sync_state IN ('pending','synced','drift','failed'))");
        DB::statement('ALTER TABLE dns_profiles ADD CONSTRAINT dns_profile_version_valid CHECK (version > 0 AND (synced_version IS NULL OR synced_version > 0))');

        Schema::create('dns_profile_syncs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('dns_profile_id');
            $table->uuid('resolver_id');
            $table->integer('version');
            $table->string('state', 16)->default('pending');
            $table->jsonb('applied_policy');
            $table->char('digest', 64);
            $table->timestampTz('attempted_at');
            $table->timestampTz('applied_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestampsTz();
            $table->unique(['dns_profile_id', 'resolver_id', 'version']);
            $table->foreign(['organization_id', 'dns_profile_id'])->references(['organization_id', 'id'])->on('dns_profiles')->restrictOnDelete();
            $table->foreign(['organization_id', 'resolver_id'])->references(['organization_id', 'id'])->on('dns_resolvers')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE dns_profile_syncs ADD CONSTRAINT dns_profile_sync_state_valid CHECK (state IN ('pending','synced','drift','failed'))");
        DB::statement('ALTER TABLE dns_profile_syncs ADD CONSTRAINT dns_profile_sync_version_valid CHECK (version > 0)');
    }

    public function down(): void
    {
        foreach (['dns_profile_syncs', 'dns_profiles', 'dns_resolvers'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Smart DNS records must be preserved; restore a verified backup or migrate forward.');
            }
        }
        Schema::dropIfExists('dns_profile_syncs');
        Schema::dropIfExists('dns_profiles');
        Schema::dropIfExists('dns_resolvers');
    }
};
