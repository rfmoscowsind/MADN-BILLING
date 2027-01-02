<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS qa_isolation_events (
    id bigserial PRIMARY KEY,
    subscription_id bigint NOT NULL,
    actor_id bigint REFERENCES users(id) ON DELETE SET NULL,
    event varchar(32) NOT NULL CHECK (event IN ('simulated_isolation','payment_queued','simulated_restore','simulation_reset')),
    due_date date,
    source varchar(24) NOT NULL DEFAULT 'qa_simulation' CHECK (source='qa_simulation'),
    occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS qa_isolation_events_recent
    ON qa_isolation_events (subscription_id, occurred_at DESC);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS qa_isolation_events');
    }
};
