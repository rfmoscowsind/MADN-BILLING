<?php
use Illuminate\Support\Facades\Route;

Route::post('/workspace/{action}', function(\Illuminate\Http\Request $r,string $action){
    return \App\Workspace::handle($r,$action);
})->middleware(['auth','throttle:100,1']);
