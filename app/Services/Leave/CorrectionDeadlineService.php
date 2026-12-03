<?php

namespace App\Services\Leave;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** CT-DEC-025: versioned development proposals, not an executable expiry policy. */
class CorrectionDeadlineService
{
    public function __construct(private readonly ConfirmedVersionLookup $versions) {}

    public function record(int $revisionId, int $actionId, CarbonImmutable $returned): void
    {
        $returned = $returned->setTimezone('Asia/Kuala_Lumpur');
        $eligible = DB::table('leave_correction_policies')->where('effective_from', '<=', $returned->toDateString());
        // Unconfirmed proposals cannot displace an already activated policy.
        $policy = (clone $eligible)->whereNotNull('activated_by')->where('activated_at', '<=', $returned->format('Y-m-d H:i:s'))
            ->orderByDesc('effective_from')->first()
            ?? $eligible->orderByDesc('effective_from')->first();
        $days = (int) ($policy->working_days ?? 5);
        $cutoff = $policy->cutoff_time ?? '17:00:00';
        $reminder = (int) ($policy->reminder_days_before ?? 1);
        $dates = [];
        $due = null;
        $remind = null;
        $reason = null;
        try {
            $cursor = $returned->startOfDay();
            // Bound the scan; incomplete future calendar coverage must not be guessed.
            for ($i = 0; $i < 730 && count($dates) < $days; $i++) {
                $cursor = $cursor->addDay();
                $date = $cursor->toDateString();
                $schedule = $this->versions->workingScheduleFor($date);
                $calendar = $this->versions->calendarFor($date);
                if (in_array($cursor->dayOfWeekIso, $schedule->working_weekdays, true)
                    && ! in_array($date, $calendar['holidays'], true)) {
                    $dates[] = ['date' => $date, 'schedule_id' => $schedule->id, 'calendar_id' => $calendar['version']->id];
                }
            }
            if (count($dates) !== $days || $days < 1 || $reminder < 1 || $reminder >= $days) {
                throw new RuntimeException('Incomplete correction deadline.');
            }
            $due = $dates[$days - 1]['date'].' '.$cutoff;
            $remind = $dates[$days - 1 - $reminder]['date'];
        } catch (RuntimeException $exception) {
            // Manual return remains valid even if the preview has no confirmed calendar.
            // Do not infer future holidays or change the existing approval/reservation workflow.
            if ($exception instanceof \Illuminate\Database\QueryException) {
                throw $exception;
            }
            $reason = 'Kalendar atau jadual bekerja belum lengkap untuk pengiraan cadangan.';
            $dates = [];
            $due = null;
            $remind = null;
        }
        DB::table('leave_correction_deadlines')->insert([
            'revision_id' => $revisionId, 'return_action_id' => $actionId,
            'policy_id' => $policy?->id, 'working_days' => $days, 'cutoff_time' => $cutoff,
            'enforced' => $due !== null && $policy?->activated_at !== null && $policy?->activated_by !== null
                && $policy->activated_at <= $returned->format('Y-m-d H:i:s'),
            'reminder_days_before' => $reminder, 'returned_at' => $returned->format('Y-m-d H:i:s'),
            'proposed_due_at' => $due, 'proposed_reminder_on' => $remind,
            'working_date_snapshot' => $dates === [] ? null : json_encode($dates, JSON_THROW_ON_ERROR),
            'review_reason' => $reason,
        ]);
        app(CorrectionExpiryService::class)->returned($revisionId);
    }

    public function resubmitted(int $revisionId): void
    {
        DB::table('leave_correction_deadlines')->where('revision_id', $revisionId)
            ->whereNull('resubmitted_at')->update(['resubmitted_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
    }
}
