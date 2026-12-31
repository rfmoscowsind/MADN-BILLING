<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        DB::statement("ALTER TABLE qa_scenarios
            ADD COLUMN clock_date date, ADD COLUMN next_due date,
            ADD COLUMN dispatch_at timestamptz,
            ADD COLUMN dns21 text DEFAULT 'Resolve only',
            ADD COLUMN dns23 text DEFAULT 'Resolve only',
            ADD COLUMN down21 boolean NOT NULL DEFAULT false,
            ADD COLUMN down23 boolean NOT NULL DEFAULT false,
            ADD COLUMN scheduled boolean NOT NULL DEFAULT false");
    }
    public function down(): void {
        DB::statement('ALTER TABLE qa_scenarios DROP COLUMN clock_date, DROP COLUMN next_due,
            DROP COLUMN dispatch_at, DROP COLUMN dns21, DROP COLUMN dns23,
            DROP COLUMN down21, DROP COLUMN down23, DROP COLUMN scheduled');
    }
};
