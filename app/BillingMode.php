<?php
namespace App;

final class BillingMode
{
    public static function simulator(): bool
    {
        return app()->environment('local','testing') && config('billing.simulation') === true;
    }
}
