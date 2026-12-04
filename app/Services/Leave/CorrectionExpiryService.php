<?php

namespace App\Services\Leave;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use DomainException;

class CorrectionExpiryService
{
    public function notice(object $deadline, object $request, int $recipient, string $event, string $message): void
    {
        DB::table('leave_correction_notices')->upsert([[
            'deadline_id' => $deadline->id, 'recipient_id' => $recipient,
            'event' => $event, 'request_reference' => $request->request_key,
            'message' => $message, 'created_at' => $this->now(),
        ]], ['deadline_id', 'recipient_id', 'event'], ['event']);
    }

    public function returned(int $revisionId): void
    {
        $d = DB::table('leave_correction_deadlines')->where('revision_id', $revisionId)->first();
        $r = DB::table('leave_request_revisions as revision')->join('leave_requests as request', 'request.id', '=', 'revision.request_id')
            ->where('revision.id', $revisionId)->first(['request.*']);
        $reason = DB::table('leave_workflow_actions')->where('id', $d->return_action_id)->value('reason');
        $due = $d->proposed_due_at === null ? 'Belum tersedia; semakan HR diperlukan.' : $d->proposed_due_at.' MYT'.($d->enforced ? '' : ' (cadangan sahaja)');
        $this->notice($d, $r, (int) $r->requester_user_id, 'RETURNED',
            'Permohonan dipulangkan: '.$reason.'. Tarikh dipulangkan: '.$d->returned_at.' MYT. Tempoh: '.$d->working_days.' hari bekerja. Tarikh akhir: '.$due);
    }

    public function candidateIds(): \Illuminate\Database\Query\Builder
    {
        return DB::table('leave_correction_deadlines')->where('enforced', true)
            ->whereNull('resubmitted_at')->whereNull('closed_at')
            ->whereNotNull('proposed_due_at')->where('proposed_reminder_on', '<=', substr($this->now(), 0, 10));
    }

    public function process(int $deadlineId, ?User $actor = null, ?string $finding = null, ?string $evidence = null): string
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new DomainException('Correction expiry is restricted to development.');
        }
        if ($actor !== null && (! $actor->can('leave.attendance.review') || ! $actor->can('leave.reports.view') || $actor->status !== 'ACTIVE')) {
            throw new DomainException('Akses semakan HR diperlukan.');
        }
        return DB::transaction(function () use ($deadlineId, $actor, $finding, $evidence): string {
            // Serialize deadline closure/reminders with calendar activation and resubmission.
            if (DB::table('leave_calendar_confirmation_guard')->where('id', 1)->lockForUpdate()->first() === null) {
                throw new DomainException('Guard kalendar tidak tersedia.');
            }
            $candidate = DB::table('leave_correction_deadlines as deadline')
                ->join('leave_request_revisions as revision', 'revision.id', '=', 'deadline.revision_id')
                ->join('leave_requests as request', 'request.id', '=', 'revision.request_id')
                ->where('deadline.id', $deadlineId)->first(['request.id', 'request.employee_id']);
            if ($candidate === null) return 'NOT_FOUND';
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            $r = DB::table('leave_requests')->where('id', $candidate->id)->lockForUpdate()->first();
            $d = DB::table('leave_correction_deadlines')->where('id', $deadlineId)->lockForUpdate()->first();
            if ($employee === null || $r === null || $d === null) return 'NOT_FOUND';
            if ($actor !== null && ((int) $r->requester_user_id === (int) $actor->id || (int) $employee->user_id === (int) $actor->id)) {
                throw new DomainException('Tidak boleh memproses rekod sendiri.');
            }
            $revision = DB::table('leave_request_revisions')->where('id', $d->revision_id)->lockForUpdate()->first();
            if ($r->status !== 'DRAFT' || $r->leave_type !== 'AL' || $r->current_step_order !== null
                || $revision === null || (int) $revision->request_id !== (int) $r->id
                || (int) $revision->revision !== (int) $r->current_revision || $d->resubmitted_at !== null || $d->closed_at !== null) return 'INACTIVE';
            if (! $d->enforced || $d->proposed_due_at === null) return 'POLICY_PENDING';
            $now = $this->now();
            $today = substr($now, 0, 10);
            if ($now <= $d->proposed_due_at) {
                if ($d->proposed_reminder_on !== null && $today >= $d->proposed_reminder_on) {
                    $amendment = DB::table('leave_correction_deadline_amendments')->where('deadline_id', $d->id)
                        ->where(fn ($q) => $q->whereColumn('old_due_at', '<>', 'new_due_at')
                            ->orWhereColumn('old_reminder_on', '<>', 'new_reminder_on')
                            ->orWhere(fn ($q) => $q->whereNull('old_reminder_on')->whereNotNull('new_reminder_on')))
                        ->orderByDesc('id')->value('id');
                    $event = $amendment === null ? 'REMINDER' : 'RM:'.$amendment;
                    $this->notice($d, $r, (int) $r->requester_user_id, $event,
                        'Peringatan: hantar semula pembetulan sebelum '.$d->proposed_due_at.' MYT.');
                    return 'REMINDER_RECORDED';
                }
                return 'NOT_DUE';
            }
            $reservation = DB::table('leave_reservations')->where('id', $revision->reservation_id)->lockForUpdate()->first();
            if ($reservation === null || $reservation->status !== 'RELEASED'
                || DB::table('leave_reservations')->where('active_request_key', $r->request_key)->exists()) return 'RESERVATION_REVIEW';
            $dates = DB::table('leave_request_days')->where('revision_id', $revision->id)->pluck('leave_date');
            $unknown = $dates->isEmpty() || (bool) $r->attendance_review_required;
            $started = $dates->contains(fn ($date): bool => $date <= $today);
            if ($unknown || $started || $d->review_opened_at !== null) {
                if ($d->review_opened_at === null) {
                    DB::table('leave_correction_deadlines')->where('id', $d->id)->update(['review_opened_at' => $now]);
                    $this->notifyHr($d, $r, 'REVIEW', 'Tempoh pembetulan tamat. Semak kehadiran dan penggunaan cuti sebenar sebelum sebarang tindakan.');
                }
                if ($finding !== null) {
                    if ($actor === null || ! in_array($finding, ['USED', 'NOT_USED'], true) || trim((string) $evidence) === '') {
                        throw new DomainException('Dapatan dan bukti HR diperlukan.');
                    }
                    if ($d->finding !== null) {
                        if ($d->finding !== $finding || $d->finding_evidence !== trim((string) $evidence)) throw new DomainException('Dapatan telah direkodkan; pembetulan memerlukan semakan berasingan.');
                    } else {
                        if ($finding === 'NOT_USED' && ($unknown || $dates->contains(fn ($date): bool => $date >= $today))) {
                            throw new DomainException('Semua tarikh cuti mesti berlalu dan rekod lengkap sebelum mengesahkan tiada penggunaan.');
                        }
                        DB::table('leave_correction_deadlines')->where('id', $d->id)->update([
                            'finding' => $finding, 'finding_evidence' => trim((string) $evidence),
                            'reviewed_by' => $actor->id, 'reviewed_at' => $now,
                        ]);
                        $d->finding = $finding;
                        $d->reviewed_at = $now;
                    }
                }
                if ($actor === null || $unknown || $d->finding !== 'NOT_USED'
                    || $dates->contains(fn ($date): bool => $date >= substr((string) $d->reviewed_at, 0, 10))) return 'HR_REVIEW';
            }
            // The request and revision are locked in the same order as resubmission.
            // No second reservation release, ledger debit, or payroll action.
            DB::table('leave_correction_deadlines')->where('id', $d->id)->update([
                'closed_at' => $now, 'recovered_by' => $actor?->id, 'close_reason' => 'CORRECTION_DEADLINE_EXPIRED',
            ]);
            DB::table('leave_requests')->where('id', $r->id)->update(['status' => 'CANCELLED', 'updated_at' => now()]);
            $message = 'Dibatalkan oleh Sistem: tempoh pembetulan '.$d->working_days.' hari bekerja tamat. Ini bukan penolakan pelulus. Tiada pemotongan atau pelepasan baki kedua.';
            $this->notice($d, $r, (int) $r->requester_user_id, 'CLOSED', $message);
            $this->notifyHr($d, $r, 'CLOSED', $message);
            return 'CLOSED';
        }, 3);
    }

    private function notifyHr(object $deadline, object $request, string $event, string $message): void
    {
        User::permission('leave.attendance.review')->where('status', 'ACTIVE')->chunkById(100, function ($users) use ($deadline, $request, $event, $message): void {
            foreach ($users as $user) {
                if ($user->can('leave.reports.view')) $this->notice($deadline, $request, (int) $user->id, $event, $message);
            }
        });
    }

    private function now(): string
    {
        return now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s');
    }
}
