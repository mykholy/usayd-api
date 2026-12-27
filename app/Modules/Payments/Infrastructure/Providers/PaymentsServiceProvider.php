<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Providers;

use App\Modules\Payments\Application\Ports\SubscriptionReader;
use App\Modules\Payments\Contracts\SubscriptionCreditPort;
use App\Modules\Payments\Infrastructure\Persistence\EloquentSubscriptionReader;
use Illuminate\Support\ServiceProvider;

final class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SubscriptionReader::class, EloquentSubscriptionReader::class);
        $this->app->bind(SubscriptionCreditPort::class, EloquentSubscriptionReader::class);
    }
}
