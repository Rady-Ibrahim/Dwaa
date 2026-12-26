<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('rankings:recalculate')->dailyAt('00:05');
Schedule::command('uploads:prune-old --days=30')->weekly();
Schedule::command('catalog:cleanup-stale --days=30 --delete')
    ->cron('0 3 */10 * *')
    ->withoutOverlapping();
