<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('phone_verified_at')->nullable();
            $table->text('mfa_secret')->nullable();
            $table->bigInteger('mfa_last_step')->nullable();
            $table->jsonb('mfa_recovery_hashes')->nullable();
            $table->unsignedBigInteger('auth_version')->default(1);
        });

        Schema::table('organizations', function (Blueprint $table): void {
            $table->boolean('mfa_required')->default(false);
        });

        Schema::create('identity_assists', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 32);
            $table->string('token_hash', 64);
            $table->unsignedBigInteger('auth_version');
            $table->timestampTz('expires_at');
            $table->primary(['user_id', 'purpose']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_assists');
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('mfa_required'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn([
            'phone_verified_at', 'mfa_secret', 'mfa_last_step', 'mfa_recovery_hashes', 'auth_version',
        ]));
    }
};
