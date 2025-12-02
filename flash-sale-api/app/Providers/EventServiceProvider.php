<?php

namespace App\Providers;

use App\Events\ProductStockUpdated;
use App\Listeners\ClearProductCache;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        ProductStockUpdated::class => [
            ClearProductCache::class,
        ],
    ];
}
