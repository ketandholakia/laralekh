<?php

use App\Jobs\OpsWorkerHeartbeatJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new OpsWorkerHeartbeatJob)->everyMinute()->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=168')->daily();
