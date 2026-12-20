<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nas_inventory_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('nas_id');
            $table->jsonb('capabilities');
            $table->jsonb('profiles');
            $table->char('digest', 64);
            $table->foreignUuid('observed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('observed_at');
            $table->foreign(['organization_id', 'nas_id'])->references(['organization_id', 'id'])->on('nas_devices')->restrictOnDelete();
            $table->index(['organization_id', 'nas_id', 'observed_at'], 'nas_inventory_latest');
        });
        DB::statement("ALTER TABLE nas_inventory_snapshots ADD CONSTRAINT nas_inventory_digest CHECK (digest ~ '^[0-9a-f]{64}$')");
    }

    public function down(): void
    {
        if (DB::table('nas_inventory_snapshots')->exists()) {
            throw new RuntimeException('Preserve NAS discovery evidence with a forward migration or verified restore.');
        }
        Schema::dropIfExists('nas_inventory_snapshots');
    }
};
