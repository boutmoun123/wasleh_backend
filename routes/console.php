<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('wasla:notify-expiring-jobs')->hourly()->withoutOverlapping(30)->onOneServer()
    ->when(fn (): bool => config('features.job_alerts') === true);
Schedule::command('wasla:purge-retired-uploads --apply')->daily()->withoutOverlapping(60)->onOneServer()
    ->when(fn (): bool => config('wasla.schedule_upload_cleanup'));

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
