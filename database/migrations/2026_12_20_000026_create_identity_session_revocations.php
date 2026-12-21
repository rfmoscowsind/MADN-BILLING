<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_session_revocations', function (Blueprint $table): void {
            $table->string('session_ref', 64)->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('revoked_at');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        if (DB::table('identity_session_revocations')->exists()) {
            throw new RuntimeException('Preserve session revocation decisions; drain requests and invalidate affected sessions before an authorized rollback.');
        }
        Schema::dropIfExists('identity_session_revocations');
    }
};
