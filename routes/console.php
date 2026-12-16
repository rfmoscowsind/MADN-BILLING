<?php

use App\Domain\Billing\RecurringBilling;
use App\Domain\Network\Provisioning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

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


Artisan::command('billing:run {organization} {--limit=100}', function (): int {
    $organization = (int) $this->argument('organization');
    $limit = (int) $this->option('limit');
    if ($organization < 1 || $limit < 1 || $limit > 1000) {
        return 1;
    }
    $result = (new RecurringBilling)->run($organization, $limit);
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));

    return 0;
});

if (config('billing.scheduler_enabled') && (int) config('billing.organization_id') > 0) {
    Schedule::command('billing:run '.(int) config('billing.organization_id'))->hourly()->withoutOverlapping();
}
if (config('network.enabled') && (int) config('network.organization_id') > 0) {
    Schedule::command('network:sync '.(int) config('network.organization_id'))->everyMinute()->withoutOverlapping();
}
