<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        DB::statement("ALTER TABLE manual_payments ADD COLUMN method text CHECK (method IN ('cash','transfer'))");
    }
    public function down(): void {
        DB::statement("ALTER TABLE manual_payments DROP COLUMN method");
    }
};
