<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('code', 40);
            $table->integer('current_revision')->default(1);
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('product_revisions', function (Blueprint $table): void {
            $table->foreignId('organization_id');
            $table->uuid('product_id');
            $table->integer('revision');
            $table->string('name', 160);
            $table->string('billing_mode', 16);
            $table->string('access_type', 16);
            $table->bigInteger('monthly_price_idr');
            $table->integer('download_kbps');
            $table->integer('upload_kbps');
            $table->bigInteger('installation_fee_idr');
            $table->string('installation_timing', 16);
            $table->boolean('available');
            $table->timestampTz('created_at');
            $table->primary(['organization_id', 'product_id', 'revision']);
            $table->foreign(['organization_id', 'product_id'])
                ->references(['organization_id', 'id'])->on('products')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE product_revisions ADD CONSTRAINT product_terms_valid CHECK (revision > 0 AND monthly_price_idr BETWEEN 0 AND 1000000000000 AND installation_fee_idr BETWEEN 0 AND 1000000000000 AND download_kbps BETWEEN 1 AND 10000000 AND upload_kbps BETWEEN 1 AND 10000000 AND billing_mode IN ('prepaid', 'postpaid') AND access_type IN ('pppoe', 'ipoe', 'static') AND ((installation_fee_idr = 0 AND installation_timing = 'free') OR (installation_fee_idr > 0 AND installation_timing IN ('before_install', 'after_install'))))");

        Schema::table('service_locations', function (Blueprint $table): void {
            $table->unique(['organization_id', 'customer_id', 'id'], 'service_locations_org_customer_id_unique');
        });
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id');
            $table->uuid('customer_id');
            $table->uuid('location_id');
            $table->uuid('product_id');
            $table->integer('product_revision');
            $table->uuid('request_id');
            $table->string('status', 24)->default('pending_installation');
            $table->timestampTz('activated_at')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'location_id', 'request_id'], 'subscriptions_request_unique');
            $table->foreign(['organization_id', 'customer_id', 'location_id'], 'subscriptions_location_fk')
                ->references(['organization_id', 'customer_id', 'id'])->on('service_locations')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_id', 'product_revision'], 'subscriptions_product_revision_fk')
                ->references(['organization_id', 'product_id', 'revision'])->on('product_revisions')->restrictOnDelete();
            $table->index(['organization_id', 'location_id', 'created_at']);
        });
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT subscription_pending_only CHECK (status IN ('pending_installation', 'cancelled') AND activated_at IS NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::table('service_locations', function (Blueprint $table): void {
            $table->dropUnique('service_locations_org_customer_id_unique');
        });
        Schema::dropIfExists('product_revisions');
        Schema::dropIfExists('products');
    }
};
