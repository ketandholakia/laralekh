<?php

declare(strict_types=1);

use App\Jobs\OpsWorkerHeartbeatJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('exposes /up liveness and /health/readiness JSON probe', function () {
    $this->get('/up')->assertSuccessful();

    $this->getJson('/health/readiness')
        ->assertSuccessful()
        ->assertJson([
            'status' => 'ok',
            'checks' => [
                'database' => 'ok',
                'cache' => 'ok',
            ],
        ]);
});

it('runs ops:health check and verifies worker heartbeat and failed-job thresholds', function () {
    // Baseline without --check-worker passes
    $this->artisan('ops:health --json')
        ->assertSuccessful();

    // Missing worker heartbeat fails when --check-worker is set
    Cache::forget(OpsWorkerHeartbeatJob::CACHE_KEY);
    $this->artisan('ops:health --check-worker --json')
        ->assertFailed();

    // Dispatching heartbeat job marks worker healthy
    (new OpsWorkerHeartbeatJob)->handle();
    $this->artisan('ops:health --check-worker --json')
        ->assertSuccessful();

    $output = '';
    Artisan::call('ops:health', ['--check-worker' => true, '--json' => true]);
    $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['status'])->toBe('ok')
        ->and($decoded['checks']['database']['status'])->toBe('ok')
        ->and($decoded['checks']['cache']['status'])->toBe('ok')
        ->and($decoded['checks']['worker_heartbeat']['status'])->toBe('ok');

    // Stale heartbeat (> 180s) fails
    Cache::put(OpsWorkerHeartbeatJob::CACHE_KEY, now()->subSeconds(300)->toIso8601String(), 300);
    $this->artisan('ops:health --check-worker')
        ->assertFailed();

    // Failed jobs exceeding max-failed threshold fails
    DB::table('failed_jobs')->insert([
        'uuid' => (string) str()->uuid(),
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'Simulated failure',
        'failed_at' => now(),
    ]);
    $this->artisan('ops:health --max-failed=0')
        ->assertFailed();
});
