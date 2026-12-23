<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->uuid('subscription_id')->nullable();
            $table->uuid('customer_account_id')->nullable();
            $table->string('subject', 200);
            $table->string('state', 20)->default('open');
            $table->string('priority', 20)->default('normal');
            $table->foreignUuid('assigned_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('first_response_due_at');
            $table->timestampTz('first_response_at')->nullable();
            $table->timestampTz('resolve_due_at');
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['organization_id', 'customer_account_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->index(['organization_id', 'state', 'created_at']);
        });
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_ticket_state_valid CHECK (state IN ('open','assigned','in_progress','waiting','resolved','closed'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_ticket_priority_valid CHECK (priority IN ('low','normal','high','urgent'))");
        DB::statement('ALTER TABLE support_tickets ADD CONSTRAINT support_ticket_customer_or_subscription CHECK (customer_account_id IS NOT NULL OR subscription_id IS NOT NULL)');

        Schema::create('ticket_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('ticket_id');
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('author_user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 20);
            $table->text('body');
            $table->timestampTz('created_at');
            $table->timestampTz('read_at')->nullable();
            $table->foreign(['organization_id', 'ticket_id'])->references(['organization_id', 'id'])->on('support_tickets')->restrictOnDelete();
            $table->index(['organization_id', 'ticket_id', 'created_at']);
        });
        DB::statement("ALTER TABLE ticket_messages ADD CONSTRAINT ticket_message_kind_valid CHECK (kind IN ('customer','internal_note','reply'))");

        Schema::create('ticket_state_history', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('ticket_id');
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('from_state', 20)->nullable();
            $table->string('to_state', 20);
            $table->foreignUuid('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'ticket_id'])->references(['organization_id', 'id'])->on('support_tickets')->restrictOnDelete();
        });

        Schema::create('notification_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('event', 100);
            $table->string('channel', 20);
            $table->string('subject', 200);
            $table->text('body');
            $table->boolean('enabled')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'event', 'channel']);
        });
        DB::statement("ALTER TABLE notification_templates ADD CONSTRAINT notification_template_channel_valid CHECK (channel IN ('in_app','email','wa','fcm'))");

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->uuid('customer_account_id')->nullable();
            $table->uuid('subscription_id')->nullable();
            $table->string('event', 100);
            $table->string('title', 200);
            $table->text('body');
            $table->timestampTz('read_at')->nullable();
            $table->string('dedup_key', 160);
            $table->timestampsTz();
            $table->unique(['organization_id', 'dedup_key']);
            $table->foreign(['organization_id', 'customer_account_id'])->references(['organization_id', 'id'])->on('customer_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->index(['organization_id', 'created_at']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('notification_id');
            $table->string('channel', 20);
            $table->string('state', 20);
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestampTz('attempted_at')->nullable();
            $table->timestampsTz();
            $table->foreign('notification_id')->references('id')->on('notifications')->cascadeOnDelete();
            $table->index(['notification_id', 'created_at']);
        });
        DB::statement("ALTER TABLE notification_deliveries ADD CONSTRAINT notification_delivery_channel_valid CHECK (channel IN ('in_app','email','wa','fcm'))");
        DB::statement("ALTER TABLE notification_deliveries ADD CONSTRAINT notification_delivery_state_valid CHECK (state IN ('pending','sent','failed','skipped'))");
    }

    public function down(): void
    {
        foreach (['ticket_state_history', 'ticket_messages', 'support_tickets', 'notification_deliveries', 'notifications', 'notification_templates'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Helpdesk and notification history must be preserved; restore a verified backup or migrate forward.');
            }
        }
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('notification_templates');
        Schema::dropIfExists('ticket_state_history');
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('support_tickets');
    }
};
