<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->uuid('ticket_id');
            $table->uuid('message_id')->nullable();
            $table->foreignUuid('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('visibility', 16);
            $table->string('filename', 160);
            $table->string('content_type', 60);
            $table->integer('byte_size');
            $table->char('sha256', 64);
            $table->string('storage_key', 200);
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'ticket_id'])->references(['organization_id', 'id'])->on('support_tickets')->restrictOnDelete();
            $table->index(['organization_id', 'ticket_id', 'created_at']);
        });
        DB::statement("ALTER TABLE ticket_attachments ADD CONSTRAINT ticket_attachment_valid CHECK (visibility IN ('customer','internal') AND content_type IN ('image/png','image/jpeg','image/webp','application/pdf','text/plain') AND byte_size BETWEEN 1 AND 5242880 AND sha256 ~ '^[0-9a-f]{64}$')");
    }

    public function down(): void
    {
        if (DB::table('ticket_attachments')->exists()) {
            throw new RuntimeException('Ticket attachments exist. Preserve them with a forward migration or a verified restore.');
        }
        Schema::dropIfExists('ticket_attachments');
    }
};
