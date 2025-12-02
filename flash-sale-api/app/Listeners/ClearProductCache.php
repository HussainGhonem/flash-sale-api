<?php

namespace App\Listeners;

use App\Events\ProductStockUpdated;
use Illuminate\Support\Facades\Cache;

class ClearProductCache
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(ProductStockUpdated $event): void
    {
        Cache::forget('product_' . $event->productId);
    }
}
