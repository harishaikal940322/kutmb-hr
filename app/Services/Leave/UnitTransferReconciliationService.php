<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class UnitTransferReconciliationService
{
    public function process(int $requestId): string
    {
        if (! app()->environment(['local', 'testing']) || ! config('leave_automation.unit_transfer_enabled')
            || DB::getDatabaseName() !== 'kutmb_hr_dev') return 'DISABLED';

        return DB::transaction(function () use ($requestId): string {
            foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard', 'office_assignment_guard'] as $guard) {
                if (DB::table($guard)->where('id', 1)->lockForUpdate()->first() === null) return 'GUARD_MISSING';
            }
            $candidate = DB::table('leave_requests')->where('id', $requestId)->first(['employee_id']);
            if ($candidate === null) return 'INACTIVE';
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            $request = DB::table('leave_requests')->where('id', $requestId)->lockForUpdate()->first();
            if ($employee === null || $request === null || $request->status !== 'WAITING_UNIT_MANAGER_SUPPORT'
                || (int) $employee->user_id !== (int) $request->requester_user_id) return 'INACTIVE';
            $revision = DB::table('leave_request_revisions')->where('request_id', $requestId)->where('revision', $request->current_revision)->first();
            if ($revision === null) return 'HR_REVIEW';
            $step = DB::table('leave_effective_approval_steps')->where('revision_id', $revision->id)->where('step_order', $request->current_step_order)->first();
            if ($step === null || $step->stage_code !== 'UNIT_MANAGER_SUPPORT' || $step->office_code !== 'PU'
                || DB::table('leave_workflow_actions')->where('approval_step_id', $step->id)->exists()) return 'HR_REVIEW';

            $today = now('Asia/Kuala_Lumpur')->toDateString();
            $current = DB::table('employee_assignments')->where('employee_id', $employee->id)->where('effective_from', '<=', $today)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->lockForUpdate()->get();
            if ($current->count() !== 1) return 'HR_REVIEW';
            $new = $current->first();
            if ((int) $new->unit_id === (int) $step->unit_id) return 'UNCHANGED';
            $transfer = DB::table('leave_unit_transfer_confirmations')->where('employee_id', $employee->id)->where('new_assignment_id', $new->id)
                ->where('effective_on', '<=', $today)->first();
            if ($transfer === null || $transfer->effective_on !== $new->effective_from) return 'HR_REVIEW';
            $old = DB::table('employee_assignments')->where('id', $transfer->old_assignment_id)->where('employee_id', $employee->id)->first();
            if ($old === null || (int) $old->unit_id !== (int) $step->unit_id
                || (int) $old->category_id !== (int) $new->category_id
                || $old->effective_to !== CarbonImmutable::parse($transfer->effective_on)->subDay()->toDateString()) return 'HR_REVIEW';
            $intent = DB::table('leave_request_range_intents')->where('revision_id', $revision->id)->first();
            $days = DB::table('leave_request_days')->where('revision_id', $revision->id)->pluck('leave_date');
            if ($intent === null || $intent->starts_on < $transfer->effective_on || $days->isEmpty()
                || ($new->effective_to !== null && $intent->ends_on > $new->effective_to)
                || $days->contains(fn ($date) => $date < $new->effective_from || ($new->effective_to !== null && $date > $new->effective_to))) return 'HR_REVIEW';
            if (app(LeaveApprovalAssignmentResolver::class)->pendingRoleChangeReason((int) $request->requester_user_id, (int) $revision->id) !== null) return 'HR_REVIEW';
            $offices = DB::table('approval_assignments')->where('office_code', 'PU')->where('unit_id', $new->unit_id)
                ->where('effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
                ->lockForUpdate()->get();
            if ($offices->count() !== 1) return 'HR_REVIEW';
            $office = $offices->first();
            $recipient = User::query()->find($office->user_id);
            if ($recipient === null || $recipient->status !== 'ACTIVE' || $recipient->username === null
                || ! $recipient->can('leave.request.decide') || (int) $recipient->id === (int) $request->requester_user_id) return 'HR_REVIEW';
            $now = now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s');
            $id = DB::table('leave_unit_support_reassignments')->insertGetId([
                'transfer_id' => $transfer->id, 'approval_step_id' => $step->id, 'previous_assignment_id' => $step->assignment_id,
                'assignment_id' => $office->id, 'assignee_user_id' => $recipient->id, 'unit_id' => $new->unit_id, 'created_at' => $now,
            ]);
            DB::table('leave_unit_transfer_notices')->insert([
                'reassignment_id' => $id, 'recipient_id' => $recipient->id, 'event' => 'UNIT_SUPPORT_REASSIGNED',
                'request_reference' => $request->request_key, 'message' => 'Sokongan permohonan cuti dipindahkan kepada anda selepas pertukaran unit disahkan HR.',
                'created_at' => $now,
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => null, 'action_code' => 'leave.unit_support.reassigned',
                'target_ref' => 'leave_request:'.$requestId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'unit_transfer_scheduler', 'correlation_id' => 'unit_reassignment:'.$id],
            ]);
            return 'REASSIGNED';
        }, 3);
    }
}
