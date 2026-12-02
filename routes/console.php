<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// January 1 at 00:00 MYT, then daily same-year retry; command itself verifies target and authority.
if (app()->environment(['local', 'testing']) && config('leave_automation.enabled')) {
    Schedule::command('leave:year-transition')->dailyAt('00:00')->timezone('Asia/Kuala_Lumpur')
        ->withoutOverlapping(120);
    Schedule::command('leave:new-hire-credit')->dailyAt('00:05')->timezone('Asia/Kuala_Lumpur')
        ->withoutOverlapping(120);
}
