<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->smallInteger('due_day_anchor')->nullable();
        });
        DB::statement('UPDATE subscriptions SET due_day_anchor = EXTRACT(DAY FROM due_date)::smallint WHERE due_date IS NOT NULL');
        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_due_day_anchor_check CHECK (due_day_anchor BETWEEN 1 AND 31)');

        Schema::create('subscription_due_date_audits', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->date('old_due_date')->nullable();
            $table->date('new_due_date');
            $table->foreignId('admin_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('changed_at');
            $table->index('subscription_id');
        });
    }

    public function down(): void
    {
        if (DB::table('subscription_due_date_audits')->exists()) {
            throw new RuntimeException('Preserve subscription due-date audit history');
        }
        Schema::drop('subscription_due_date_audits');
        DB::statement('ALTER TABLE subscriptions DROP CONSTRAINT subscriptions_due_day_anchor_check');
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('due_day_anchor');
        });
    }
};
