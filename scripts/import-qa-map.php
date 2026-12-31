<?php
use Illuminate\Support\Facades\DB;
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('local') || DB::connection()->getDatabaseName()!=='madn_billing_m0_1_qa_20261230')exit(2);
set_exception_handler(function(Throwable $e){fwrite(STDERR,get_class($e).PHP_EOL);exit(1);});
$rows=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
DB::transaction(function()use($rows){
    $parents=DB::table('gis_points')->where('kind','ODP')->pluck('id','name');
    foreach($rows as $r){
        $xy=array_map('trim',explode(',',$r['coords']));
        if(count($xy)!==2 || !is_numeric($xy[0]) || !is_numeric($xy[1]))throw new InvalidArgumentException();
        $parent=$r['odp']===null?null:($parents[$r['parent']]??throw new InvalidArgumentException());
        DB::table('gis_legacy_customers')->updateOrInsert(['legacy_id'=>$r['id']],
            ['lat'=>$xy[0],'lng'=>$xy[1],'parent_id'=>$parent,'serial'=>$r['serial']]);
    }
});
echo count($rows)." GIS records\n";
