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

Artisan::command('leave:correction-expiry', function () {
    if (! app()->environment(['local', 'testing']) || ! config('leave_automation.correction_enabled')) {
        $this->error('Correction automation is disabled.');
        return 1;
    }
    if (\Illuminate\Support\Facades\DB::getDatabaseName() !== 'kutmb_hr_dev') {
        $this->error('Correction automation requires the verified synthetic kutmb_hr_dev database.');
        return 1;
    }
    $service = app(\App\Services\Leave\CorrectionExpiryService::class);
    $counts = [];
    $failed = false;
    $service->candidateIds()->select('id')->chunkById(100, function ($rows) use ($service, &$counts, &$failed) {
        foreach ($rows as $row) {
            try {
                $result = $service->process((int) $row->id);
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            } catch (\Throwable $exception) {
                report($exception);
                $failed = true;
                $this->error('Correction deadline '.$row->id.' failed; retry remains available.');
            }
        }
    });
    $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
    return $failed ? 1 : 0;
})->purpose('Process activated correction deadlines and in-app reminders');

if (app()->environment(['local', 'testing']) && config('leave_automation.correction_enabled')) {
    Schedule::command('leave:correction-expiry')->everyFiveMinutes()->withoutOverlapping(10);
}

Artisan::command('leave:pending-reminders', function () {
    if (! app()->environment(['local', 'testing']) || ! config('leave_automation.pending_reminder_enabled')
        || \Illuminate\Support\Facades\DB::getDatabaseName() !== 'kutmb_hr_dev') {
        $this->error('Pending reminders require opt-in and the verified synthetic kutmb_hr_dev database.');
        return 1;
    }
    $service = app(\App\Services\Leave\PendingApprovalReminderService::class);
    $counts = [];
    $failed = false;
    $service->candidateIds()->chunkById(100, function ($rows) use ($service, &$counts, &$failed) {
        foreach ($rows as $row) {
            try {
                $result = $service->process((int) $row->id);
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            } catch (\Throwable $exception) {
                report($exception);
                $failed = true;
                $this->error('Pending reminder request '.$row->id.' failed.');
            }
        }
    });
    $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
    return $failed ? 1 : 0;
})->purpose('Send configured in-app reminders to current leave approvers');

if (app()->environment(['local', 'testing']) && config('leave_automation.pending_reminder_enabled')) {
    Schedule::command('leave:pending-reminders')->everyFiveMinutes()->withoutOverlapping(10);
}

Artisan::command('leave:unit-transfer-reconcile', function () {
    if (! app()->environment(['local', 'testing']) || ! config('leave_automation.unit_transfer_enabled')
        || \Illuminate\Support\Facades\DB::getDatabaseName() !== 'kutmb_hr_dev') {
        $this->error('Unit transfer reconciliation requires opt-in and synthetic development database.');
        return 1;
    }
    $service = app(\App\Services\Leave\UnitTransferReconciliationService::class);
    $counts = []; $failed = false;
    \Illuminate\Support\Facades\DB::table('leave_requests')->where('status', 'WAITING_UNIT_MANAGER_SUPPORT')->select('id')->chunkById(100, function ($rows) use ($service, &$counts, &$failed) {
        foreach ($rows as $row) {
            try { $result = $service->process((int) $row->id); $counts[$result] = ($counts[$result] ?? 0) + 1; }
            catch (\Throwable $e) { report($e); $failed = true; }
        }
    });
    $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
    return $failed ? 1 : 0;
})->purpose('Reconcile unsupported leave after confirmed effective unit transfers');

if (app()->environment(['local', 'testing']) && config('leave_automation.unit_transfer_enabled')) {
    Schedule::command('leave:unit-transfer-reconcile')->everyFiveMinutes()->withoutOverlapping(10);
}
