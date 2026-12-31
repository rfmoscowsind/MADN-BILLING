<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 public function up():void { DB::statement("ALTER TABLE gis_points ADD COLUMN route_json jsonb NOT NULL DEFAULT '[]'"); }
 public function down():void { DB::statement("ALTER TABLE gis_points DROP COLUMN route_json"); }
};