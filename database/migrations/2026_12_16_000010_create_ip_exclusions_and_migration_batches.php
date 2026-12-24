<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_exclusions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('domain_id');
            $table->uuid('pool_id');
            $table->ipAddress('network');
            $table->string('reason', 250);
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'domain_id', 'pool_id'])->references(['organization_id', 'domain_id', 'id'])->on('ip_pools')->restrictOnDelete();
            $table->unique(['organization_id', 'domain_id', 'network']);
        });
        DB::statement('ALTER TABLE ip_exclusions ALTER COLUMN network TYPE cidr USING network::cidr');
        DB::statement('ALTER TABLE ip_exclusions ADD CONSTRAINT exclusion_ipv4_valid CHECK (family(network) = 4 AND masklen(network) BETWEEN 8 AND 32)');

        Schema::create('migration_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('source', 120);
            $table->jsonb('observations');
            $table->jsonb('preview');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_note', 500)->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->unique(['organization_id', 'request_id']);
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('ip_exclusions')->exists() || DB::table('migration_batches')->exists()) {
            throw new RuntimeException('Network planning history exists. Use a forward migration or verified restore.');
        }
        Schema::dropIfExists('migration_batches');
        Schema::dropIfExists('ip_exclusions');
    }
};
