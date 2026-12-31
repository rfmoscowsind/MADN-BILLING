<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        foreach(['plans','subscriptions','invoices'] as $t){
            DB::statement("ALTER TABLE $t ADD COLUMN billing_mode text NOT NULL DEFAULT 'prepaid' CHECK(billing_mode IN ('prepaid','postpaid')), ADD COLUMN terms_days integer NOT NULL DEFAULT 0 CHECK(terms_days BETWEEN 0 AND 90)");
        }
        foreach(['subscriptions','invoices'] as $t)DB::statement("ALTER TABLE $t ADD COLUMN period_start date, ADD COLUMN period_end date");
        DB::statement("CREATE TABLE expenses(id bigserial PRIMARY KEY, spent_on date NOT NULL, category text NOT NULL, description text NOT NULL, amount bigint NOT NULL CHECK(amount>0), reference text NOT NULL UNIQUE, actor bigint NOT NULL REFERENCES users(id), created_at timestamptz DEFAULT now())");
    }
    public function down():void {
        if(DB::table('expenses')->exists())throw new RuntimeException('Archive expenses first');
        foreach(['plans','subscriptions','invoices'] as $t){
            if(DB::table($t)->where('billing_mode','postpaid')->exists())throw new RuntimeException('Preserve postpaid history');
            DB::statement("ALTER TABLE $t DROP COLUMN billing_mode, DROP COLUMN terms_days");
        }
        foreach(['subscriptions','invoices'] as $t)DB::statement("ALTER TABLE $t DROP COLUMN period_start, DROP COLUMN period_end");
        DB::statement('DROP TABLE expenses');
    }
};
