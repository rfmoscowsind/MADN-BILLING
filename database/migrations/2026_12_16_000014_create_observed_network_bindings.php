<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('observed_network_bindings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained();
            $table->uuid('subscription_id');
            $table->uuid('nas_id');
            $table->string('pppoe_username', 64);
            $table->string('serial', 128);
            $table->string('acs_device_id', 255);
            $table->ipAddress('observed_ip');
            $table->string('note', 500);
            $table->uuid('bound_by');
            $table->timestampTz('observed_at');
            $table->timestampTz('released_at')->nullable();
            $table->uuid('released_by')->nullable();
            $table->string('release_reason', 500)->nullable();
            $table->timestampsTz();
        });
        foreach (['subscription_id', 'pppoe_username', 'serial', 'acs_device_id'] as $field) {
            DB::statement('CREATE UNIQUE INDEX observed_binding_'.$field.'_unique ON observed_network_bindings (organization_id, '.$field.') WHERE released_at IS NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('observed_network_bindings');
    }
};
