<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PendingApprovalReminderService
{
    private const PENDING = ['WAITING_UNIT_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_FINAL', 'WAITING_SECRETARY_FINAL'];

    public function candidateIds(): Builder
    {
        return DB::table('leave_requests')->whereIn('status', self::PENDING)->whereNotNull('current_step_order')->select('id');
    }

    public function process(int $requestId): string
    {
        if (! app()->environment(['local', 'testing']) || ! config('leave_automation.pending_reminder_enabled')
            || DB::getDatabaseName() !== 'kutmb_hr_dev') {
            return 'DISABLED';
        }
        return DB::transaction(function () use ($requestId): string {
            foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard', 'office_assignment_guard'] as $guard) {
                if (DB::table($guard)->where('id', 1)->lockForUpdate()->first() === null) return 'GUARD_MISSING';
            }
            $candidate = DB::table('leave_requests')->where('id', $requestId)->first(['employee_id']);
            if ($candidate === null) return 'INACTIVE';
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            $request = DB::table('leave_requests')->where('id', $requestId)->lockForUpdate()->first();
            if ($request === null || $employee === null || (int) $employee->user_id !== (int) $request->requester_user_id
                || ! in_array($request->status, self::PENDING, true) || $request->current_step_order === null) return 'INACTIVE';
            $revision = DB::table('leave_request_revisions')->where('request_id', $requestId)->where('revision', $request->current_revision)->first();
            if ($revision === null) return 'SCOPE_REVIEW';
            $step = DB::table('leave_effective_approval_steps')->where('revision_id', $revision->id)->where('step_order', $request->current_step_order)->first();
            if ($step === null || app(LeaveWorkflowTransitionPlanner::class)->statusForStage($step->stage_code) !== $request->status
                || (int) $step->assignee_user_id === (int) $request->requester_user_id
                || DB::table('leave_workflow_actions')->where('approval_step_id', $step->id)->exists()) return 'SCOPE_REVIEW';
            $now = CarbonImmutable::now('Asia/Kuala_Lumpur');
            $today = $now->toDateString();
            $assignment = DB::table('approval_assignments')->where('id', $step->assignment_id)->lockForUpdate()->first();
            $recipient = User::query()->find($step->assignee_user_id);
            if ($assignment === null || $recipient === null || $recipient->status !== 'ACTIVE' || $recipient->username === null
                || ! $recipient->can('leave.request.decide') || (int) $assignment->user_id !== (int) $recipient->id
                || $assignment->office_code !== $step->office_code || $assignment->unit_id != $step->unit_id
                || $assignment->effective_from > $today || ($assignment->effective_to !== null && $assignment->effective_to < $today)) return 'SCOPE_REVIEW';
            if (app(LeaveApprovalAssignmentResolver::class)->pendingRoleChangeReason((int) $request->requester_user_id, (int) $revision->id) !== null) return 'SCOPE_REVIEW';
            if ($step->stage_code === 'UNIT_MANAGER_SUPPORT') {
                $units = DB::table('employee_assignments')->where('employee_id', $employee->id)->where('effective_from', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->get(['unit_id']);
                if ($units->count() !== 1 || (int) $units->first()->unit_id !== (int) $step->unit_id || $step->unit_id === null) return 'SCOPE_REVIEW';
            }
            $anchor = $revision->created_at;
            if ((int) $step->step_order > 1) {
                $previous = DB::table('leave_approval_steps')->where('revision_id', $revision->id)->where('step_order', (int) $step->step_order - 1)->value('id');
                $actions = DB::table('leave_workflow_actions')->where('revision_id', $revision->id)->where('approval_step_id', $previous)
                    ->whereIn('action_code', ['SUPPORT', 'NOT_SUPPORT'])->get(['created_at']);
                if ($actions->count() !== 1) return 'SCOPE_REVIEW';
                $anchor = $actions->first()->created_at;
            }
            $start = CarbonImmutable::parse($anchor, config('app.timezone'))->setTimezone('Asia/Kuala_Lumpur')->startOfDay();
            $policy = DB::table('leave_pending_reminder_policies')->where('effective_from', '<=', $start->toDateString())->orderByDesc('effective_from')->first();
            if ($policy === null) return 'POLICY_PENDING';
            $last = DB::table('leave_pending_reminder_notices')->where('approval_step_id', $step->id)->orderByDesc('sequence')->first();
            $sequence = $last === null ? 1 : (int) $last->sequence + 1;
            if ($sequence > (int) $policy->max_notices) return 'LIMIT';
            $days = $last === null ? (int) $policy->first_days : (int) $policy->repeat_days;
            if ($days < 1) return 'POLICY_PENDING';
            $from = $last === null ? $start : CarbonImmutable::parse($last->created_at, 'Asia/Kuala_Lumpur')->startOfDay();
            $due = $this->due($from, $days, $policy->day_basis, $now->startOfDay());
            if ($due === null) return 'NOT_DUE_OR_CALENDAR_MISSING';
            $id = DB::table('leave_pending_reminder_notices')->insertGetId([
                'policy_id' => $policy->id, 'approval_step_id' => $step->id, 'recipient_id' => $recipient->id,
                'sequence' => $sequence, 'event' => 'PENDING_APPROVAL', 'request_reference' => $request->request_key,
                'message' => 'Permohonan cuti masih menunggu tindakan anda. Semak Sokongan & Kelulusan.',
                'due_on' => $due, 'created_at' => $now->format('Y-m-d H:i:s'),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => null, 'action_code' => 'leave.pending_reminder.sent',
                'target_ref' => 'leave_request:'.$requestId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'pending_reminder_scheduler', 'correlation_id' => 'pending_reminder:'.$id],
            ]);
            return 'SENT';
        }, 3);
    }

    /** Count dates after the anchor; send only when the selected basis reaches the target date. */
    private function due(CarbonImmutable $from, int $days, string $basis, CarbonImmutable $today): ?string
    {
        if ($basis === 'CALENDAR') {
            $due = $from->addDays($days);
            return $due <= $today ? $due->toDateString() : null;
        }
        if ($basis !== 'WORKING') return null;
        $lookup = app(ConfirmedVersionLookup::class);
        $count = 0;
        for ($date = $from->addDay(); $date <= $today; $date = $date->addDay()) {
            try {
                $value = $date->toDateString();
                $schedule = $lookup->workingScheduleFor($value);
                $calendar = $lookup->calendarFor($value);
            } catch (\RuntimeException) {
                return null;
            }
            if (in_array($date->dayOfWeekIso, $schedule->working_weekdays, true) && ! in_array($value, $calendar['holidays'], true)) {
                if (++$count === $days) return $value;
            }
        }
        return null;
    }
}
