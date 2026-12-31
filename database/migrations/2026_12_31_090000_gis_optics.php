<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        DB::statement("ALTER TABLE gis_points ADD COLUMN optical jsonb NOT NULL DEFAULT '{}'");
        DB::statement("ALTER TABLE gis_legacy_customers ADD COLUMN route_json jsonb NOT NULL DEFAULT '[]'");
    }
    public function down(): void {
        if(DB::table('gis_points')->whereRaw("optical <> '{}'")->exists() ||
           DB::table('gis_legacy_customers')->whereRaw("route_json <> '[]'")->exists())throw new RuntimeException('Archive GIS first');
        DB::statement('ALTER TABLE gis_points DROP COLUMN optical');
        DB::statement('ALTER TABLE gis_legacy_customers DROP COLUMN route_json');
    }
};
