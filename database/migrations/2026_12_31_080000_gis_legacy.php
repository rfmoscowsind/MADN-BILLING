<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void {
        DB::statement("CREATE TABLE gis_legacy_customers (
            legacy_id bigint PRIMARY KEY CHECK(legacy_id>0),
            lat double precision NOT NULL CHECK(lat BETWEEN -85 AND 85),
            lng double precision NOT NULL CHECK(lng BETWEEN -180 AND 180),
            parent_id bigint REFERENCES gis_points(id), serial text UNIQUE)");
    }
    public function down():void {
        if(DB::table('gis_legacy_customers')->exists())throw new RuntimeException('Archive GIS import first');
        DB::statement('DROP TABLE gis_legacy_customers');
    }
};
