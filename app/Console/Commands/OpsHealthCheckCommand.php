<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\OpsWorkerHeartbeatJob;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class OpsHealthCheckCommand extends Command
{
    protected $signature = 'ops:health
        {--check-worker : Verify that the queue worker heartbeat is fresh (<= 180s)}
        {--max-failed=5 : Maximum tolerated rows in failed_jobs before reporting degraded}
        {--quick : Skip failed_jobs count check for fast container liveness probes}
        {--json : Output machine-readable JSON}';

    protected $description = 'Verify database, cache, failed-job backlog, and queue worker health.';

    public function handle(): int
    {
        $checks = [];
        $healthy = true;

        try {
            DB::select('SELECT 1');
            $checks['database'] = ['status' => 'ok'];
        } catch (Throwable $e) {
            $checks['database'] = ['status' => 'fail', 'error' => $e->getMessage()];
            $healthy = false;
        }

        try {
            $probeKey = 'ops:health_probe';
            Cache::put($probeKey, '1', 10);
            $val = Cache::get($probeKey);
            $checks['cache'] = $val === '1' ? ['status' => 'ok'] : ['status' => 'fail', 'error' => 'Cache readback mismatch'];
            if ($val !== '1') {
                $healthy = false;
            }
        } catch (Throwable $e) {
            $checks['cache'] = ['status' => 'fail', 'error' => $e->getMessage()];
            $healthy = false;
        }

        if (! $this->option('quick')) {
            $maxFailed = max(0, (int) $this->option('max-failed'));
            try {
                $failedCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
                $ok = $failedCount <= $maxFailed;
                $checks['failed_jobs'] = ['status' => $ok ? 'ok' : 'fail', 'count' => $failedCount, 'max' => $maxFailed];
                if (! $ok) {
                    $healthy = false;
                }
            } catch (Throwable $e) {
                $checks['failed_jobs'] = ['status' => 'fail', 'error' => $e->getMessage()];
                $healthy = false;
            }
        }

        if ($this->option('check-worker')) {
            $raw = Cache::get(OpsWorkerHeartbeatJob::CACHE_KEY);
            if (! is_string($raw) || $raw === '') {
                $checks['worker_heartbeat'] = ['status' => 'fail', 'error' => 'No worker heartbeat recorded'];
                $healthy = false;
            } else {
                $ts = CarbonImmutable::parse($raw);
                $ageSeconds = (int) $ts->diffInSeconds(now());
                $fresh = $ageSeconds <= 180;
                $checks['worker_heartbeat'] = [
                    'status' => $fresh ? 'ok' : 'fail',
                    'last_seen' => $raw,
                    'age_seconds' => $ageSeconds,
                ];
                if (! $fresh) {
                    $healthy = false;
                }
            }
        }

        $payload = [
            'status' => $healthy ? 'ok' : 'degraded',
            'checked_at' => now()->toIso8601String(),
            'checks' => $checks,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($checks as $name => $info) {
                $label = strtoupper((string) $info['status']);
                $this->line(sprintf('[%s] %s', $label, $name));
            }
        }

        return $healthy ? self::SUCCESS : self::FAILURE;
    }
}
