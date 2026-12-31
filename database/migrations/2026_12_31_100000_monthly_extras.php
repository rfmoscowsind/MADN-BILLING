<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        foreach(['subscriptions','invoices'] as $table)DB::statement("ALTER TABLE $table ADD COLUMN extras jsonb NOT NULL DEFAULT '[]'");
    }
    public function down():void {
        foreach(['subscriptions','invoices'] as $table){
            if(DB::table($table)->whereRaw("extras <> '[]'")->exists())throw new RuntimeException('Archive extras first');
            DB::statement("ALTER TABLE $table DROP COLUMN extras");
        }
    }
};
