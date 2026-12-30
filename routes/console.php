<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('inventory:sync', function () {
    foreach (['acs','router'] as $kind) {
        \App\Network::collect($kind);
    }
});

Artisan::command('traffic:sample',function(){
    (new \App\BillingNetwork)->sample();
});
