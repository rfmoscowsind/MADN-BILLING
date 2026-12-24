<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('network_topologies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->char('request_hash', 64);
            $table->string('name', 100);
            $table->string('olt_ref', 64);
            $table->string('pon_ref', 64);
            $table->integer('version');
            $table->jsonb('document');
            $table->uuid('created_by');
            $table->uuid('updated_by');
            $table->timestampTz('archived_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->unique(['organization_id', 'id'], 'topology_org_id_unique');
            $table->unique(['organization_id', 'request_id'], 'topology_request_unique');
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->restrictOnDelete();
            $table->index(['organization_id', 'archived_at', 'updated_at'], 'topology_list_index');
        });
        DB::statement("ALTER TABLE network_topologies ADD CONSTRAINT topology_document_valid CHECK (version > 0 AND jsonb_typeof(document) = 'object')");
        DB::statement('CREATE UNIQUE INDEX topology_active_pon_unique ON network_topologies (organization_id, lower(olt_ref), lower(pon_ref)) WHERE archived_at IS NULL');

        Schema::create('network_topology_revisions', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('topology_id');
            $table->integer('version');
            $table->string('state', 16);
            $table->string('reason', 500);
            $table->uuid('actor_id');
            $table->jsonb('document');
            $table->timestampTz('created_at', 6);
            $table->primary(['organization_id', 'topology_id', 'version'], 'topology_revision_primary');
            $table->foreign(['organization_id', 'topology_id'], 'topology_revision_topology_fk')
                ->references(['organization_id', 'id'])->on('network_topologies')->restrictOnDelete();
            $table->foreign('actor_id')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE network_topology_revisions ADD CONSTRAINT topology_revision_valid CHECK (version > 0 AND state IN ('active','archived') AND jsonb_typeof(document) = 'object')");
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION madn_topology_revision_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Topology revisions are immutable' USING ERRCODE = '55000';
            END;
            $$;
            CREATE TRIGGER topology_revision_immutable BEFORE UPDATE OR DELETE ON network_topology_revisions
            FOR EACH ROW EXECUTE FUNCTION madn_topology_revision_immutable();
            SQL);

        Schema::create('network_topology_nodes', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('topology_id');
            $table->string('node_key', 64);
            $table->string('kind', 16);
            $table->string('label', 100);
            $table->string('enclosure_key', 64);
            $table->primary(['organization_id', 'topology_id', 'node_key'], 'topology_node_primary');
            $table->unique(['organization_id', 'topology_id', 'node_key', 'kind'], 'topology_node_kind_unique');
            $table->foreign(['organization_id', 'topology_id'], 'topology_node_topology_fk')
                ->references(['organization_id', 'id'])->on('network_topologies')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE network_topology_nodes ADD CONSTRAINT topology_node_kind_valid CHECK (kind IN ('root','splitter','terminal'))");

        Schema::create('network_topology_assignments', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('topology_id');
            $table->string('node_key', 64);
            $table->string('node_kind', 16)->default('terminal');
            $table->uuid('subscription_id');
            $table->integer('assigned_version');
            $table->timestampTz('assigned_at', 6);
            $table->primary(['organization_id', 'topology_id', 'node_key'], 'topology_assignment_primary');
            $table->unique(['organization_id', 'subscription_id'], 'topology_subscription_unique');
            $table->foreign(['organization_id', 'topology_id', 'node_key', 'node_kind'], 'topology_assignment_node_fk')
                ->references(['organization_id', 'topology_id', 'node_key', 'kind'])->on('network_topology_nodes')->restrictOnDelete();
            $table->foreign(['organization_id', 'subscription_id'], 'topology_assignment_subscription_fk')
                ->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'topology_id', 'assigned_version'], 'topology_assignment_revision_fk')
                ->references(['organization_id', 'topology_id', 'version'])->on('network_topology_revisions')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE network_topology_assignments ADD CONSTRAINT topology_assignment_terminal_only CHECK (node_kind = 'terminal' AND assigned_version > 0)");
    }

    public function down(): void
    {
        // PostgreSQL keeps these locks until the migration transaction ends.
        // Lock parents before dependents so no insert can race the empty guard.
        foreach (['network_topologies', 'network_topology_revisions', 'network_topology_nodes', 'network_topology_assignments'] as $table) {
            if (Schema::hasTable($table)) {
                DB::statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
                if (DB::table($table)->exists()) {
                    throw new RuntimeException('Topology records exist. Restore a verified backup or use a forward migration.');
                }
            }
        }
        Schema::dropIfExists('network_topology_assignments');
        Schema::dropIfExists('network_topology_nodes');
        Schema::dropIfExists('network_topology_revisions');
        DB::statement('DROP FUNCTION IF EXISTS madn_topology_revision_immutable()');
        Schema::dropIfExists('network_topologies');
    }
};
