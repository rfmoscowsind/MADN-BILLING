<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gis_points', function (Blueprint $table): void {
            $table->integer('capacity')->nullable();
            $table->integer('parent_port')->nullable();
            $table->integer('splitter_ratio')->nullable();
        });
        DB::statement('ALTER TABLE gis_points ADD CONSTRAINT gis_points_capacity_check CHECK (capacity IS NULL OR capacity >= 0)');
        DB::statement('ALTER TABLE gis_points ADD CONSTRAINT gis_points_parent_port_check CHECK (parent_port IS NULL OR parent_port > 0)');
        DB::statement('ALTER TABLE gis_points ADD CONSTRAINT gis_points_splitter_ratio_check CHECK (splitter_ratio IS NULL OR splitter_ratio > 0)');
        DB::statement('CREATE UNIQUE INDEX gis_points_parent_port_unique ON gis_points(parent_id, parent_port) WHERE parent_id IS NOT NULL AND parent_port IS NOT NULL');
        DB::statement("COMMENT ON COLUMN gis_points.splitter_ratio IS 'Output count in a 1:N splitter ratio; 1:8 is stored as 8'");

        Schema::create('gis_settings', function (Blueprint $table): void {
            $table->smallInteger('id')->primary();
            $table->double('home_lat')->nullable();
            $table->double('home_lng')->nullable();
            $table->smallInteger('home_zoom')->nullable();
        });
        DB::statement('ALTER TABLE gis_settings ADD CONSTRAINT gis_settings_singleton_check CHECK (id = 1)');
        DB::statement('ALTER TABLE gis_settings ADD CONSTRAINT gis_settings_home_lat_check CHECK (home_lat IS NULL OR home_lat BETWEEN -85 AND 85)');
        DB::statement('ALTER TABLE gis_settings ADD CONSTRAINT gis_settings_home_lng_check CHECK (home_lng IS NULL OR home_lng BETWEEN -180 AND 180)');
        DB::statement('ALTER TABLE gis_settings ADD CONSTRAINT gis_settings_home_zoom_check CHECK (home_zoom IS NULL OR home_zoom BETWEEN 0 AND 19)');
        DB::statement('ALTER TABLE gis_settings ADD CONSTRAINT gis_settings_home_complete_check CHECK ((home_lat IS NULL AND home_lng IS NULL AND home_zoom IS NULL) OR (home_lat IS NOT NULL AND home_lng IS NOT NULL AND home_zoom IS NOT NULL))');
    }

    public function down(): void
    {
        if (DB::table('gis_settings')->exists()) {
            throw new RuntimeException('Preserve the saved GIS map home before rolling back');
        }
        if (DB::table('gis_points')->whereNotNull('capacity')->exists()
            || DB::table('gis_points')->whereNotNull('parent_port')->exists()
            || DB::table('gis_points')->whereNotNull('splitter_ratio')->exists()) {
            throw new RuntimeException('Preserve GIS capacity and port assignments before rolling back');
        }

        Schema::drop('gis_settings');
        DB::statement('DROP INDEX IF EXISTS gis_points_parent_port_unique');
        DB::statement('ALTER TABLE gis_points DROP CONSTRAINT IF EXISTS gis_points_capacity_check');
        DB::statement('ALTER TABLE gis_points DROP CONSTRAINT IF EXISTS gis_points_parent_port_check');
        DB::statement('ALTER TABLE gis_points DROP CONSTRAINT IF EXISTS gis_points_splitter_ratio_check');
        Schema::table('gis_points', function (Blueprint $table): void {
            $table->dropColumn(['capacity', 'parent_port', 'splitter_ratio']);
        });
    }
};
