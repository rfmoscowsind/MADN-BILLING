<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 160);
            $table->string('phone', 16)->unique();
            $table->string('email', 254)->nullable();
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestampsTz();
        });

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
            $table->index('user_id');
        });

        Schema::create('organization_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_owner')->default(false);
            $table->timestampsTz();
            $table->unique(['organization_id', 'user_id']);
            $table->unique(['organization_id', 'id']);
        });

        Schema::create('organization_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->jsonb('permissions');
            $table->timestampsTz();
            $table->unique(['organization_id', 'name']);
            $table->unique(['organization_id', 'id']);
        });

        Schema::create('membership_roles', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['membership_id', 'role_id']);
            $table->foreign(['organization_id', 'membership_id'])
                ->references(['organization_id', 'id'])->on('organization_memberships')->cascadeOnDelete();
            $table->foreign(['organization_id', 'role_id'])
                ->references(['organization_id', 'id'])->on('organization_roles')->cascadeOnDelete();
        });

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 100);
            $table->string('subject_id', 100)->nullable();
            $table->jsonb('details');
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('membership_roles');
        Schema::dropIfExists('organization_roles');
        Schema::dropIfExists('organization_memberships');
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
