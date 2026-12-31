<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        DB::statement('ALTER TABLE support_tickets ADD COLUMN assignee_id bigint REFERENCES users(id) ON DELETE SET NULL');
        DB::statement('ALTER TABLE ticket_posts ADD COLUMN attachment text, ADD COLUMN image_type text');
    }
    public function down():void {
        if(DB::table('ticket_posts')->whereNotNull('attachment')->exists() || DB::table('support_tickets')->whereNotNull('assignee_id')->exists())throw new RuntimeException('Archive ticket data first');
        DB::statement('ALTER TABLE ticket_posts DROP COLUMN attachment, DROP COLUMN image_type');
        DB::statement('ALTER TABLE support_tickets DROP COLUMN assignee_id');
    }
};
