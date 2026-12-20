<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('managed_network_profiles', function (Blueprint $table): void {
            $table->uuid('mapping_id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('nas_id');
            $table->string('local_profile', 100);
            $table->string('radius_group', 100)->unique();
            $table->integer('version');
            $table->integer('applied_version')->default(0);
            $table->timestampTz('applied_at')->nullable();
            $table->unique(['organization_id', 'nas_id', 'local_profile']);
            $table->foreign(['organization_id', 'nas_id', 'mapping_id'], 'managed_profile_mapping_fk')->references(['organization_id', 'nas_id', 'id'])->on('network_profile_mappings')->restrictOnDelete();
        });
        Schema::create('network_profile_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('mapping_id');
            $table->uuid('nas_id');
            $table->uuid('request_id');
            $table->string('mode', 16);
            $table->string('status', 16)->default('preview');
            $table->integer('version');
            $table->jsonb('desired');
            $table->jsonb('preview');
            $table->char('preview_sha256', 64);
            $table->string('reason', 500);
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->integer('attempts')->default(0);
            $table->string('last_error', 80)->nullable();
            $table->unique(['organization_id', 'request_id']);
            $table->foreign(['organization_id', 'nas_id', 'mapping_id'], 'profile_operation_mapping_fk')->references(['organization_id', 'nas_id', 'id'])->on('network_profile_mappings')->restrictOnDelete();
            $table->index(['organization_id', 'status', 'available_at']);
        });
        DB::statement("ALTER TABLE managed_network_profiles ADD CONSTRAINT managed_profile_versions CHECK (version>0 AND applied_version>=0 AND applied_version<=version)");
        DB::statement("ALTER TABLE network_profile_operations ADD CONSTRAINT profile_operation_valid CHECK (version>0 AND attempts>=0 AND mode IN ('create','adopt','reconcile') AND status IN ('preview','queued','applied','failed') AND (status='preview' OR confirmed_at IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX profile_operation_current ON network_profile_operations(organization_id,mapping_id) WHERE status IN ('queued','failed')");
    }

    public function down(): void
    {
        if (DB::table('managed_network_profiles')->exists() || DB::table('network_profile_operations')->exists()) {
            throw new RuntimeException('Managed network profile history exists; use a reviewed forward migration or verified restore.');
        }
        Schema::dropIfExists('network_profile_operations');
        Schema::dropIfExists('managed_network_profiles');
    }
};
