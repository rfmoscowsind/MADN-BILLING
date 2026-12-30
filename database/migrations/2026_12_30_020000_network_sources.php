<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('network_sources', function (Blueprint $t) {
            $t->string('kind')->primary();
            $t->string('host');
            $t->integer('port');
            $t->string('username')->nullable();
            $t->text('password')->nullable();
            $t->integer('seconds')->default(60);
            $t->text('snapshot')->nullable();
            $t->timestampTz('synced_at')->nullable();
            $t->timestampTz('attempted_at')->nullable();
            $t->boolean('failed')->default(false);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('network_sources');
    }
};
