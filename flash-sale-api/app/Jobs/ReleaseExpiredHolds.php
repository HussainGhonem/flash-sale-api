<?php

namespace App\Jobs;

use App\Events\ProductStockUpdated;
use App\Models\Hold;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReleaseExpiredHolds implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info('Starting ReleaseExpiredHolds job.');

        // Get expired holds that haven't been used yet
        $expiredHolds = Hold::where('expires_at', '<=', now())
            ->whereNull('used_at')
            ->get();

        foreach ($expiredHolds as $hold) {
            DB::transaction(function () use ($hold) {
                // Re-fetch the hold with a lock to prevent race conditions
                $lockedHold = Hold::lockForUpdate()->find($hold->id);

                // Double-check if it's still expired and not used by another process
                if ($lockedHold && $lockedHold->expires_at->lte(now()) && is_null($lockedHold->used_at)) {
                    $lockedHold->delete(); // Or mark as released, depending on desired history
                    event(new ProductStockUpdated($lockedHold->product_id));
                    Log::info('Expired hold released', [
                        'hold_id' => $lockedHold->id,
                        'product_id' => $lockedHold->product_id,
                        'qty' => $lockedHold->qty,
                    ]);
                }
            });
        }

        Log::info('Finished ReleaseExpiredHolds job.');
    }
}
