<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
 public function up(): void {
    Schema::create('plans', function(Blueprint $t) {
        $t->id();
        $t->string('name')->unique();
        $t->integer('speed');
        $t->bigInteger('price');
        $t->string('profile');
        $t->boolean('active')->default(true);
        $t->timestampsTz();
    });
    Schema::table('subscriptions',function(Blueprint $t){
        $t->foreignId('plan_id')->nullable()->constrained('plans');
        $t->bigInteger('price')->nullable();
        $t->integer('speed')->nullable();
        $t->string('profile')->nullable();
    });
    Schema::create('traffic_samples',function(Blueprint $t){
        $t->foreignId('device_id')->constrained()->cascadeOnDelete();
        $t->timestampTz('sampled_at');
        $t->primary(['device_id','sampled_at']);
        $t->string('source');
        foreach(['up','down','up_bps','down_bps','up_delta','down_delta'] as $k) $t->bigInteger($k)->nullable();
        $t->string('uptime')->nullable();
    });
 }
 public function down(): void {
    Schema::dropIfExists('traffic_samples');
    Schema::table('subscriptions',function(Blueprint $t){
        $t->dropConstrainedForeignId('plan_id');
        $t->dropColumn(['speed','price','profile']);
    });
    Schema::dropIfExists('plans');
 }
};
