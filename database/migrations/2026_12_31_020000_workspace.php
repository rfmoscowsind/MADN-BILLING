<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
 public function up():void {
 DB::unprepared("CREATE TABLE support_tickets (
 id bigserial PRIMARY KEY, user_id bigint NOT NULL REFERENCES users(id), subject text NOT NULL,
 status text NOT NULL DEFAULT 'Baru', updated_at timestamptz NOT NULL DEFAULT now());
 CREATE TABLE ticket_posts (id bigserial PRIMARY KEY, ticket_id bigint REFERENCES support_tickets(id) ON DELETE CASCADE,
 user_id bigint NOT NULL REFERENCES users(id), body text NOT NULL, created_at timestamptz DEFAULT now());
 CREATE TABLE gis_points (id bigserial PRIMARY KEY, kind text NOT NULL, name text NOT NULL,
 lat double precision NOT NULL, lng double precision NOT NULL, subscription_id bigint UNIQUE REFERENCES subscriptions(id),
 parent_id bigint REFERENCES gis_points(id), UNIQUE(kind,name));
 CREATE TABLE qa_scenarios (subscription_id bigint PRIMARY KEY REFERENCES subscriptions(id), dns text NOT NULL DEFAULT 'Resolve only',
 blocked boolean NOT NULL DEFAULT false, payment text NOT NULL DEFAULT 'Belum dibuat', reference uuid UNIQUE,
 amount bigint, updated_at timestamptz NOT NULL DEFAULT now());
 CREATE TABLE local_notices (id bigserial PRIMARY KEY,user_id bigint NOT NULL REFERENCES users(id),event_key text UNIQUE NOT NULL,
 channel text NOT NULL, body text NOT NULL, created_at timestamptz NOT NULL DEFAULT now(), read_at timestamptz)");
 }
 public function down():void {
 foreach(['ticket_posts','support_tickets','gis_points','qa_scenarios','local_notices'] as $table)
 if(DB::table($table)->exists())throw new RuntimeException('Archive workspace records first');
 DB::unprepared('DROP TABLE ticket_posts,support_tickets,gis_points,qa_scenarios,local_notices');
 }
};
