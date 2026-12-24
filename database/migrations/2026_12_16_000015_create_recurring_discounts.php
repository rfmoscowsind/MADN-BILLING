<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_discounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('subscription_id');
            $table->uuid('request_id');
            $table->string('kind', 16);
            $table->bigInteger('value');
            $table->date('starts_on');
            $table->integer('cycle_limit')->nullable();
            $table->integer('cycles_used')->default(0);
            $table->string('reason', 500);
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('close_reason', 500)->nullable();
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->unique(['organization_id', 'request_id']);
        });
        DB::statement("ALTER TABLE billing_discounts ADD CONSTRAINT billing_discount_valid CHECK (((kind = 'nominal' AND value BETWEEN 1 AND 1000000000000) OR (kind = 'percent_bps' AND value BETWEEN 1 AND 10000)) AND (cycle_limit IS NULL OR cycle_limit BETWEEN 1 AND 120) AND cycles_used >= 0 AND (cycle_limit IS NULL OR cycles_used <= cycle_limit) AND ((closed_at IS NULL AND close_reason IS NULL) OR (closed_at IS NOT NULL AND close_reason IS NOT NULL)))");
        DB::statement('CREATE UNIQUE INDEX billing_discounts_active_unique ON billing_discounts (organization_id, subscription_id) WHERE closed_at IS NULL');
    }

    public function down(): void
    {
        if (DB::table('billing_discounts')->exists()) {
            throw new RuntimeException('Preserve discount history; use forward migration or verified restore.');
        }
        Schema::dropIfExists('billing_discounts');
    }
};
