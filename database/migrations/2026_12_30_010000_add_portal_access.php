<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('location');
            $table->string('plan');
            $table->date('due_date')->nullable();
        });
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained();
            $table->string('model');
            $table->string('serial')->nullable()->unique();
            $table->boolean('online')->nullable();
            $table->timestampTz('observed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
        Schema::dropIfExists('subscriptions');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_admin'));
    }
};
