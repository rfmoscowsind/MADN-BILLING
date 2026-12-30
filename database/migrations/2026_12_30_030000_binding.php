<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $t) {
            $t->string('method')->nullable();
            $t->string('identity')->nullable();
            $t->string('wan_ip')->nullable();
            $t->timestampTz('bound_at')->nullable();
            $t->foreignId('bound_by')->nullable()->constrained('users');
            $t->unique(['method','identity']);
        });
    }
    public function down(): void
    {
        Schema::table('devices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('bound_by');
            $t->dropColumn(['method','identity','wan_ip','bound_at']);
        });
    }
};
