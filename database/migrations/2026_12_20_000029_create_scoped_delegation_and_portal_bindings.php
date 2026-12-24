<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_memberships', function (Blueprint $table): void {
            $table->jsonb('access_scope')->default('{"all":true,"area_ids":[],"pop_ids":[],"nas_ids":[],"assignee_ids":[]}');
            $table->unsignedInteger('version')->default(1);
        });
        Schema::table('organization_roles', fn (Blueprint $table) => $table->unsignedInteger('version')->default(1));
        Schema::create('organization_scope_nodes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('kind', 8);
            $table->string('name', 100);
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'kind', 'name']);
        });
        DB::statement("ALTER TABLE organization_scope_nodes ADD CONSTRAINT organization_scope_kind_valid CHECK (kind IN ('area', 'pop'))");
        Schema::table('service_locations', function (Blueprint $table): void {
            $table->uuid('area_scope_id')->nullable();
            $table->uuid('pop_scope_id')->nullable();
            $table->foreign(['organization_id', 'area_scope_id'])->references(['organization_id', 'id'])->on('organization_scope_nodes')->restrictOnDelete();
            $table->foreign(['organization_id', 'pop_scope_id'])->references(['organization_id', 'id'])->on('organization_scope_nodes')->restrictOnDelete();
            $table->index(['organization_id', 'area_scope_id', 'pop_scope_id']);
        });
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->foreignUuid('assigned_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('assignment_version')->default(1);
            $table->index(['organization_id', 'assigned_user_id']);
        });
        Schema::create('customer_portal_bindings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('customer_id');
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('verification_reference', 120);
            $table->foreignUuid('verified_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('verified_at');
            $table->timestampTz('released_at')->nullable();
            $table->foreignUuid('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('release_reason', 500)->nullable();
            $table->unique(['organization_id', 'request_id']);
            $table->foreign(['organization_id', 'customer_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->index(['user_id', 'released_at']);
        });
        DB::statement('CREATE UNIQUE INDEX portal_binding_active_customer ON customer_portal_bindings (organization_id, customer_id) WHERE released_at IS NULL');
        DB::statement('ALTER TABLE customer_portal_bindings ADD CONSTRAINT portal_binding_release_valid CHECK ((released_at IS NULL AND released_by IS NULL AND release_reason IS NULL) OR (released_at IS NOT NULL AND released_by IS NOT NULL AND release_reason IS NOT NULL))');
        Schema::create('identity_recovery_operators', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained()->restrictOnDelete();
            $table->string('case_reference', 80);
            $table->timestampTz('granted_at');
            $table->timestampTz('revoked_at')->nullable();
        });
        Schema::table('identity_assists', fn (Blueprint $table) => $table->string('verified_recovery_phone', 16)->nullable());
    }

    public function down(): void
    {
        if (DB::table('customer_portal_bindings')->exists() || DB::table('identity_recovery_operators')->exists()
            || DB::table('organization_scope_nodes')->exists()
            || DB::table('organization_memberships')->whereRaw("(access_scope->>'all')::boolean = false")->exists()) {
            throw new RuntimeException('Identity scope or binding history exists; restore a verified backup or use a forward migration.');
        }
        Schema::dropIfExists('identity_recovery_operators');
        Schema::table('identity_assists', fn (Blueprint $table) => $table->dropColumn('verified_recovery_phone'));
        Schema::dropIfExists('customer_portal_bindings');
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropForeign(['assigned_user_id']);
            $table->dropIndex(['organization_id', 'assigned_user_id']);
            $table->dropColumn(['assigned_user_id', 'assignment_version']);
        });
        Schema::table('service_locations', function (Blueprint $table): void {
            $table->dropForeign(['organization_id', 'area_scope_id']);
            $table->dropForeign(['organization_id', 'pop_scope_id']);
            $table->dropIndex(['organization_id', 'area_scope_id', 'pop_scope_id']);
            $table->dropColumn(['area_scope_id', 'pop_scope_id']);
        });
        Schema::dropIfExists('organization_scope_nodes');
        Schema::table('organization_roles', fn (Blueprint $table) => $table->dropColumn('version'));
        Schema::table('organization_memberships', fn (Blueprint $table) => $table->dropColumn(['access_scope', 'version']));
    }
};
