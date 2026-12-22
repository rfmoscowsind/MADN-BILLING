<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('observed_network_bindings', function (Blueprint $table): void {
            $table->string('pppoe_source', 16)->default('nas');
            $table->string('device_source', 16)->default('acs');
            $table->uuid('nas_id')->nullable()->change();
            $table->string('pppoe_username', 64)->nullable()->change();
            $table->string('serial', 128)->nullable()->change();
            $table->string('acs_device_id', 255)->nullable()->change();
            $table->ipAddress('observed_ip')->nullable()->change();
            $table->timestampTz('observed_at')->nullable()->change();
        });
        DB::statement("ALTER TABLE observed_network_bindings ADD CONSTRAINT observed_binding_sources_valid CHECK (pppoe_source IN ('nas','none') AND device_source IN ('none','acs') AND ((pppoe_source = 'nas' AND nas_id IS NOT NULL AND pppoe_username IS NOT NULL) OR (pppoe_source = 'none' AND nas_id IS NULL AND pppoe_username IS NULL AND observed_ip IS NULL)) AND ((device_source = 'acs' AND serial IS NOT NULL AND acs_device_id IS NOT NULL) OR (device_source = 'none' AND serial IS NULL AND acs_device_id IS NULL)))");
    }

    public function down(): void
    {
        if (DB::table('observed_network_bindings')->where('pppoe_source', 'none')->orWhere('device_source', '<>', 'acs')->exists()) {
            throw new RuntimeException('Optional-source bindings require a data-preserving forward rollback.');
        }
        DB::statement('ALTER TABLE observed_network_bindings DROP CONSTRAINT observed_binding_sources_valid');
        Schema::table('observed_network_bindings', function (Blueprint $table): void {
            $table->dropColumn(['pppoe_source', 'device_source']);
            $table->uuid('nas_id')->nullable(false)->change();
            $table->string('pppoe_username', 64)->nullable(false)->change();
            $table->string('serial', 128)->nullable(false)->change();
            $table->string('acs_device_id', 255)->nullable(false)->change();
            $table->ipAddress('observed_ip')->nullable(false)->change();
            $table->timestampTz('observed_at')->nullable(false)->change();
        });
    }
};
