<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        DB::unprepared("CREATE TABLE invoices (
            id bigserial PRIMARY KEY,
            subscription_id bigint NOT NULL REFERENCES subscriptions(id),
            user_id bigint NOT NULL REFERENCES users(id),
            due_date date NOT NULL, plan text NOT NULL, location text NOT NULL,
            amount bigint NOT NULL CHECK(amount>0),
            created_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE(subscription_id,due_date)
        );
        CREATE TABLE manual_payments (
            invoice_id bigint PRIMARY KEY REFERENCES invoices(id),
            reference text NOT NULL UNIQUE, amount bigint NOT NULL CHECK(amount>0),
            verified_by bigint NOT NULL REFERENCES users(id),
            paid_at timestamptz NOT NULL DEFAULT now(), next_due date NOT NULL
        )");
    }
    public function down(): void {
        if(DB::table('invoices')->exists()) throw new RuntimeException('Preserve invoice history');
        DB::unprepared('DROP TABLE manual_payments,invoices');
    }
};
