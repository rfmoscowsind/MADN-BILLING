<?php
return [
    'acs' => explode(',', env('ACS_ENDPOINTS', '')),
    'router' => explode(',', env('ROUTER_ENDPOINTS', '')),
];
