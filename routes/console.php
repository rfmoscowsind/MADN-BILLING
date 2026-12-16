<?php

use App\Domain\Network\Provisioning;
use Illuminate\Support\Facades\Artisan;

Artisan::command('network:sync {organization} {--limit=20}', function (): int {
    $organization = (int) $this->argument('organization');
    $limit = (int) $this->option('limit');
    if ($organization < 1 || $limit < 1 || $limit > 100) {
        return 1;
    }
    try {
        $result = (new Provisioning)->sync($organization, $limit);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return $result['failed'] ? 1 : 0;
    } catch (Throwable) {
        $this->error('Provisioning disabled or unavailable.');

        return 1;
    }
});
