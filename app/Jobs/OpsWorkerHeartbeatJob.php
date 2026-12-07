<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class OpsWorkerHeartbeatJob implements ShouldQueue
{
    use Queueable;

    public const string CACHE_KEY = 'ops:worker_heartbeat';

    public function handle(): void
    {
        Cache::put(self::CACHE_KEY, now()->toIso8601String(), 300);
    }
}
