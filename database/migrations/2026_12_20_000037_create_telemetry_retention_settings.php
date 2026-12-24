<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telemetry_retention_settings', function (Blueprint $table): void {
            $table->foreignId('organization_id')->primary()->constrained()->restrictOnDelete();
            $table->string('preset', 16);
            $table->integer('version');
            $table->foreignUuid('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('updated_at');
        });
        DB::statement("ALTER TABLE telemetry_retention_settings ADD CONSTRAINT retention_setting_valid CHECK (preset IN ('hemat','standard','extended') AND version>0)");
    }

    public function down(): void
    {
        if (DB::table('telemetry_retention_settings')->exists()) {
            throw new RuntimeException('Retention settings exist. Restore or forward migration required.');
        }
        Schema::dropIfExists('telemetry_retention_settings');
    }
};
