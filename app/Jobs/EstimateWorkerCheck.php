<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class EstimateWorkerCheck implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Cache::put('estimate:worker:last_seen', now()->toDateTimeString(), now()->addDay());
        Cache::forget('estimate:worker:probe');
    }
}
