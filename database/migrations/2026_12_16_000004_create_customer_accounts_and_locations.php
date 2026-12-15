<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 160);
            $table->string('segment', 16);
            $table->string('phone', 16)->nullable();
            $table->string('email', 254)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'segment', 'name']);
            $table->index(['organization_id', 'name']);
        });

        Schema::create('service_locations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('customer_id');
            $table->string('label', 100);
            $table->text('address');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->foreign(['organization_id', 'customer_id'])
                ->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'customer_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_locations');
        Schema::dropIfExists('customer_accounts');
    }
};
