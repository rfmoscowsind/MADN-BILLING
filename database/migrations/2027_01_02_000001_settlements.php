<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
 public function up():void {
 DB::unprepared(<<<'SQL'
 CREATE TABLE transfer_proofs (
 id bigserial PRIMARY KEY, invoice_id bigint REFERENCES invoices NOT NULL,
 image text NOT NULL, mime text NOT NULL, uploaded_at timestamptz NOT NULL DEFAULT now(),
 reviewed_by bigint REFERENCES users, reviewed_at timestamptz, rejected boolean NOT NULL DEFAULT false
 );
 CREATE UNIQUE INDEX one_pending ON transfer_proofs(invoice_id) WHERE reviewed_at IS NULL;
 CREATE TABLE settlements (
 id bigserial PRIMARY KEY, user_id bigint REFERENCES users NOT NULL, actor bigint REFERENCES users NOT NULL,
 reference text UNIQUE NOT NULL, method text NOT NULL CHECK(method IN ('transfer','cash')),
 incoming bigint NOT NULL CHECK(incoming>=0), delta bigint NOT NULL, invoice_ids jsonb NOT NULL,
 proof_id bigint UNIQUE REFERENCES transfer_proofs, paid_at timestamptz NOT NULL DEFAULT now()
 );
 CREATE INDEX wallet_owner ON settlements(user_id);
 ALTER TABLE manual_payments ADD COLUMN settlement_id bigint REFERENCES settlements;
 CREATE VIEW cash_lines AS
 WITH parts AS (
 SELECT p.*,i.plan,s.incoming,s.reference receipt,
 coalesce(sum(p.amount) OVER(PARTITION BY p.settlement_id ORDER BY p.invoice_id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),0) prior
 FROM manual_payments p JOIN invoices i ON i.id=p.invoice_id LEFT JOIN settlements s ON s.id=p.settlement_id
 )
 SELECT invoice_id,plan,paid_at,method,coalesce(receipt,reference) reference,
 CASE WHEN settlement_id IS NULL THEN amount ELSE greatest(0,least(amount,incoming-prior)) END amount
 FROM parts WHERE settlement_id IS NULL OR incoming>prior
 UNION ALL SELECT null,'Deposit',paid_at,method,reference,delta FROM settlements WHERE delta>0;
 SQL);
 }
 public function down():void {
 if(DB::table('settlements')->exists()||DB::table('transfer_proofs')->exists()) throw new RuntimeException('Preserve ledger');
 DB::unprepared('DROP VIEW cash_lines; ALTER TABLE manual_payments DROP COLUMN settlement_id; DROP TABLE settlements,transfer_proofs');
 }
};
