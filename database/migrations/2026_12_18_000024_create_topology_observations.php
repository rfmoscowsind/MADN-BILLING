<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The existing binding indexes cover only currently active identities.
        // Field evidence also checks the retained release marker while unbound.
        DB::statement('CREATE INDEX topology_binding_lifecycle_index ON observed_network_bindings (organization_id, subscription_id, (released_at IS NULL) DESC, GREATEST(created_at, COALESCE(released_at, created_at)) DESC, created_at DESC, id DESC)');
        Schema::create('network_topology_observations', function (Blueprint $table): void {
            $table->bigIncrements('sequence');
            $table->uuid('id')->unique();
            $table->foreignId('organization_id');
            $table->uuid('topology_id');
            $table->integer('version');
            $table->string('component_id', 64);
            $table->uuid('request_id');
            $table->char('request_hash', 64);
            $table->uuid('actor_id');
            $table->string('kind', 16);
            $table->string('status', 16)->nullable();
            $table->jsonb('measurement')->nullable();
            $table->string('note', 500);
            $table->jsonb('service_context');
            $table->timestampTz('observed_at', 6);
            $table->timestampTz('recorded_at', 6);
            $table->unique(['organization_id', 'topology_id', 'request_id'], 'topology_observation_request_unique');
            $table->foreign(['organization_id', 'topology_id', 'version'], 'topology_observation_revision_fk')
                ->references(['organization_id', 'topology_id', 'version'])->on('network_topology_revisions')->restrictOnDelete();
            $table->foreign('actor_id')->references('id')->on('users')->restrictOnDelete();
            $table->index(['organization_id', 'topology_id', 'version', 'kind', 'component_id', 'observed_at'], 'topology_observation_latest_index');
            $table->index(['organization_id', 'topology_id', 'version', 'observed_at', 'recorded_at', 'id'], 'topology_observation_page_index');
        });
        DB::statement("ALTER TABLE network_topology_observations ADD CONSTRAINT topology_observation_valid CHECK (version > 0 AND observed_at <= recorded_at AND jsonb_typeof(service_context) = 'object' AND ((kind = 'status' AND status IS NOT NULL AND status IN ('normal','fault','los','unknown') AND measurement IS NULL) OR (kind = 'opm' AND status IS NULL AND measurement IS NOT NULL AND jsonb_typeof(measurement) = 'object')))");
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION madn_topology_observation_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Topology field observations are immutable' USING ERRCODE = '55000';
            END;
            $$;
            CREATE TRIGGER topology_observation_immutable BEFORE UPDATE OR DELETE ON network_topology_observations
            FOR EACH ROW EXECUTE FUNCTION madn_topology_observation_immutable();
            SQL);
    }

    public function down(): void
    {
        if (Schema::hasTable('network_topology_observations')) {
            // Held through DROP by the PostgreSQL migration transaction.
            DB::statement('LOCK TABLE network_topology_observations IN ACCESS EXCLUSIVE MODE');
            if (DB::table('network_topology_observations')->exists()) {
                throw new RuntimeException('Field observations exist. Restore a verified backup or use a forward migration.');
            }
        }
        Schema::dropIfExists('network_topology_observations');
        DB::statement('DROP FUNCTION IF EXISTS madn_topology_observation_immutable()');
        DB::statement('DROP INDEX IF EXISTS topology_binding_lifecycle_index');
    }
};
