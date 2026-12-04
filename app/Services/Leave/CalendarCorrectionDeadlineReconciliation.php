<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** CT-R05-AP02: an open correction deadline may be extended, never shortened. */
class CalendarCorrectionDeadlineReconciliation
{
    public function __construct(private readonly ConfirmedVersionLookup $versions) {}

    public function plan(stdClass $draft, array $changedDates): array
    {
        if ($changedDates === []) return [];
        $holidays = DB::table('leave_calendar_days')->where('calendar_version_id', $draft->id)
            ->whereNull('cancelled_at')->whereNull('cancelled_by')->pluck('date')->all();
        $deadlines = DB::table('leave_correction_deadlines as d')
            ->join('leave_request_revisions as rev', 'rev.id', '=', 'd.revision_id')
            ->join('leave_requests as r', 'r.id', '=', 'rev.request_id')
            ->where('r.status', 'DRAFT')->whereColumn('r.current_revision', 'rev.revision')
            ->whereNull('d.closed_at')->whereNull('d.resubmitted_at')->whereNotNull('d.proposed_due_at')
            ->orderBy('d.id')->get(['d.*', 'r.id as request_id', 'r.request_key', 'r.employee_id', 'r.requester_user_id']);
        $plans = [];
        foreach ($deadlines as $deadline) {
            $affected = array_values(array_filter($changedDates, fn ($date) => $date > substr($deadline->returned_at, 0, 10)
                && $date <= substr($deadline->proposed_due_at, 0, 10)));
            if ($affected === []) continue;
            try {
                $affected = array_values(array_filter($affected, fn ($date) => in_array(
                    (int) (new DateTimeImmutable($date))->format('N'), $this->versions->workingScheduleFor($date)->working_weekdays, true)));
                if ($affected === []) continue;
                if ((int) $deadline->requester_user_id === (int) auth()->id()) {
                    throw new DomainException('Pindaan deadline permohonan sendiri memerlukan pegawai HR lain.');
                }
                $plans[] = $this->calculate($deadline, $draft, $holidays, $affected);
            } catch (\Illuminate\Database\QueryException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                throw new DomainException($deadline->request_key.': Kalendar atau jadual bagi deadline pembetulan belum lengkap.', previous: $e);
            }
        }
        return $plans;
    }

    private function workingDay(DateTimeImmutable $day, stdClass $draft, array $holidays): ?array
    {
        $date = $day->format('Y-m-d');
        $schedule = $this->versions->workingScheduleFor($date);
        if ($date >= $draft->effective_from && $date <= $draft->effective_to) {
            $calendarId = (int) $draft->id;
            $excluded = in_array($date, $holidays, true);
        } else {
            $calendar = $this->versions->calendarFor($date);
            $calendarId = (int) $calendar['version']->id;
            $excluded = in_array($date, $calendar['holidays'], true);
        }
        if ($excluded || ! in_array((int) $day->format('N'), $schedule->working_weekdays, true)) return null;
        return ['date' => $date, 'schedule_id' => (int) $schedule->id, 'calendar_id' => $calendarId];
    }

    private function calculate(object $d, stdClass $draft, array $holidays, array $affected): array
    {
        $days = (int) $d->working_days;
        $reminderDays = (int) $d->reminder_days_before;
        if ($days < 1 || $reminderDays < 1 || $reminderDays >= $days) {
            throw new \RuntimeException('Invalid recorded correction policy.');
        }
        $tz = new DateTimeZone('Asia/Kuala_Lumpur');
        $cursor = new DateTimeImmutable(substr($d->returned_at, 0, 10), $tz);
        $dates = [];
        for ($i = 0; $i < 730 && count($dates) < $days; $i++) {
            $cursor = $cursor->modify('+1 day');
            $working = $this->workingDay($cursor, $draft, $holidays);
            if ($working !== null) $dates[] = $working;
        }
        if (count($dates) !== $days) throw new \RuntimeException('Incomplete deadline calculation.');
        $candidate = $dates[$days - 1]['date'].' '.$d->cutoff_time;
        $effective = max($candidate, $d->proposed_due_at);
        // Recompute reminder relative to the retained/extended deadline, not the shorter candidate.
        $cursor = new DateTimeImmutable(substr($effective, 0, 10), $tz);
        $reminderDates = [];
        for ($i = 0; $i < 730 && count($reminderDates) < $reminderDays; $i++) {
            $cursor = $cursor->modify('-1 day');
            $working = $this->workingDay($cursor, $draft, $holidays);
            if ($working !== null) $reminderDates[] = $working;
        }
        if (count($reminderDates) !== $reminderDays) throw new \RuntimeException('Incomplete reminder calculation.');
        sort($affected);
        return ['deadline_id' => (int) $d->id, 'request_id' => (int) $d->request_id, 'request_key' => $d->request_key,
            'employee_id' => (int) $d->employee_id, 'requester_user_id' => (int) $d->requester_user_id,
            'revision_id' => (int) $d->revision_id, 'old_due' => $d->proposed_due_at,
            'old_reminder' => $d->proposed_reminder_on, 'old_snapshot' => $d->working_date_snapshot,
            'old_enforced' => (bool) $d->enforced, 'old_review_opened_at' => $d->review_opened_at,
            'old_finding' => $d->finding, 'old_reviewed_at' => $d->reviewed_at,
            'working_days' => $days, 'cutoff_time' => $d->cutoff_time, 'reminder_days_before' => $reminderDays,
            'returned_at' => $d->returned_at, 'affected_dates' => $affected, 'candidate_due' => $candidate,
            'new_due' => $effective, 'new_reminder' => $reminderDates[$reminderDays - 1]['date'],
            'new_snapshot' => $dates, 'reminder_snapshot' => $reminderDates];
    }

    public function apply(stdClass $draft, int $actor, array $changedDates, array $plans): void
    {
        if (DB::transactionLevel() < 1 || (int) auth()->id() !== $actor) {
            throw new DomainException('Transaksi pengaktifan HR diperlukan.');
        }
        // Lock in the same order as expiry and resubmission. Calendar guard is already held.
        foreach ($plans as $plan) {
            DB::table('employees')->where('id', $plan['employee_id'])->lockForUpdate()->first();
            DB::table('leave_requests')->where('id', $plan['request_id'])->lockForUpdate()->first();
            DB::table('leave_correction_deadlines')->where('id', $plan['deadline_id'])->lockForUpdate()->first();
        }
        if ($this->plan($draft, $changedDates) !== $plans) {
            throw new DomainException('Deadline pembetulan berubah. Refresh preview dan sahkan semula.');
        }
        foreach ($plans as $plan) {
            $id = DB::table('leave_correction_deadline_amendments')->insertGetId([
                'deadline_id' => $plan['deadline_id'], 'calendar_version_id' => $draft->id, 'actor_id' => $actor,
                'old_due_at' => $plan['old_due'], 'calculated_due_at' => $plan['candidate_due'], 'new_due_at' => $plan['new_due'],
                'old_reminder_on' => $plan['old_reminder'], 'new_reminder_on' => $plan['new_reminder'],
                'snapshot' => json_encode($plan, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            // Preserve the prior working-date snapshot when the candidate would shorten the deadline;
            // both candidate and reminder evidence are retained in the append-only amendment record.
            DB::table('leave_correction_deadlines')->where('id', $plan['deadline_id'])->update([
                'proposed_due_at' => $plan['new_due'], 'proposed_reminder_on' => $plan['new_reminder'],
                'working_date_snapshot' => $plan['candidate_due'] === $plan['new_due']
                    ? json_encode($plan['new_snapshot'], JSON_THROW_ON_ERROR) : $plan['old_snapshot'],
            ]);
            $deadline = DB::table('leave_correction_deadlines')->where('id', $plan['deadline_id'])->first();
            $request = DB::table('leave_requests')->where('id', $plan['request_id'])->first();
            $message = 'Pindaan kalendar: deadline pembetulan '.$plan['old_due'].' MYT → '.$plan['new_due'].' MYT. Peringatan: '.$plan['new_reminder'].'.'
                .($plan['old_enforced'] ? '' : ' Tarikh ini cadangan sahaja.')
                .($plan['old_review_opened_at'] === null ? '' : ' Semakan HR terdahulu kekal direkodkan.');
            app(CorrectionExpiryService::class)->notice($deadline, $request, $plan['requester_user_id'], 'DR:'.$id, $message);
            AuditEvent::query()->create(['occurred_at' => now(), 'actor_id' => $actor,
                'action_code' => 'leave.calendar.correction_deadline_reconciled', 'target_ref' => 'leave_request:'.$plan['request_id'],
                'outcome' => 'SUCCESS', 'metadata' => ['source' => 'calendar_reconciliation', 'correlation_id' => 'correction_deadline_amendment:'.$id]]);
        }
    }
}
