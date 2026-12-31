<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->integer('upload_speed')->nullable();
        });

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->string('access_medium', 16)->nullable();
            $table->integer('upload_speed')->nullable();
        });

        DB::statement('ALTER TABLE plans ADD CONSTRAINT plans_upload_speed_range CHECK (upload_speed IS NULL OR upload_speed BETWEEN 1 AND 100000)');
        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_upload_speed_range CHECK (upload_speed IS NULL OR upload_speed BETWEEN 1 AND 100000)');
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['access_medium', 'upload_speed']);
        });

        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('upload_speed');
        });
    }
};
