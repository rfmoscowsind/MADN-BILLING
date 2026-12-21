<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_isolation_exceptions', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->boolean('enabled')->default(false);
            $table->date('expires_on')->nullable();
            $table->string('reason', 500);
            $table->integer('version')->default(1);
            $table->foreignUuid('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->primary(['organization_id', 'subscription_id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE billing_isolation_exceptions ADD CONSTRAINT billing_isolation_exception_valid CHECK (version > 0 AND length(trim(reason)) > 0 AND (enabled OR expires_on IS NULL))');
    }

    public function down(): void
    {
        if (DB::table('billing_isolation_exceptions')->exists()) {
            throw new RuntimeException('Preserve isolation exception decisions; use a forward migration or verified restore.');
        }
        Schema::dropIfExists('billing_isolation_exceptions');
    }
};
