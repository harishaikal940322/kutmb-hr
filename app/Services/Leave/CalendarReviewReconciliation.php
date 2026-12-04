<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** CT-DEC-010: evidence and manual routing only; never authorizes a debit or refund. */
class CalendarReviewReconciliation
{
    public function plan(object $row, array $dates, array $holidays, string $kind, string $reason): array
    {
        sort($dates);
        $slots = DB::table('leave_active_slots as s')
            ->leftJoin('leave_reservation_slot_allocations as a', fn ($j) => $j->on('a.reservation_id', '=', 's.reservation_id')
                ->on('a.leave_date', '=', 's.leave_date')->on('a.session_code', '=', 's.session_code'))
            ->where('s.reservation_id', $row->reservation_id)->whereIn('s.leave_date', $dates)
            ->orderBy('s.leave_date')->orderBy('s.session_code')
            ->get(['s.id', 's.leave_date', 's.session_code', 's.status', 'a.allocation_bucket', 'a.source_year', 'a.leave_year']);
        $old = $slots->whereIn('status', ['ACTIVE', 'COMMITTED'])->count();
        $new = 0;
        $excluded = 0;
        foreach ($dates as $date) {
            $schedule = app(ConfirmedVersionLookup::class)->workingScheduleFor($date);
            if (in_array($date, $holidays, true)) {
                $excluded += $slots->where('leave_date', $date)->whereIn('status', ['ACTIVE', 'COMMITTED'])->count();
            } elseif (in_array((int) (new \DateTimeImmutable($date))->format('N'), $schedule->working_weekdays, true)) {
                if (! in_array($row->session_mode, ['FULL', 'AM', 'PM'], true)) {
                    $new = null;
                    break;
                }
                $new += $row->session_mode === 'FULL' ? 2 : 1;
            }
        }
        // A pure increase may be resolved without additional debit by explicit HR decision.
        if ($kind === 'APPROVED_REVIEW' && $row->status === 'APPROVED'
            && $reason === 'Pindaan menambah sesi cuti yang diluluskan. Tiada debit automatik; semakan HR diperlukan.'
            && $new !== null && $new > $old
            && $excluded === 0 && array_intersect($dates, $holidays) === []) {
            $kind = 'APPROVED_INCREASE';
        }
        return ['request_id' => (int) $row->id, 'request_key' => $row->request_key,
            'revision_id' => (int) $row->revision_id, 'revision' => (int) $row->revision,
            'reservation_id' => (int) $row->reservation_id, 'employee_id' => (int) $row->employee_id,
            'requester_user_id' => (int) $row->requester_user_id, 'request_status' => $row->status, 'leave_type' => $row->leave_type,
            'kind' => $kind, 'reason' => $reason, 'affected_dates' => $dates,
            'added_dates' => array_values(array_intersect($dates, $holidays)), 'before_units' => $old,
            'proposed_units' => $new, 'slots' => $slots->map(fn ($s) => (array) $s)->all()];
    }

    public function apply(int $versionId, int $actor, array $plans): void
    {
        if (DB::transactionLevel() < 1 || (int) auth()->id() !== $actor) throw new DomainException('Transaksi pengaktifan HR diperlukan.');
        $holidays = DB::table('leave_calendar_days')->where('calendar_version_id', $versionId)
            ->whereNull('cancelled_at')->whereNull('cancelled_by')->pluck('date')->all();
        foreach ($plans as $plan) {
            DB::table('employees')->where('id', $plan['employee_id'])->lockForUpdate()->first();
            $r = DB::table('leave_requests as q')->join('leave_request_revisions as r', fn ($j) => $j->on('r.request_id', '=', 'q.id')->on('r.revision', '=', 'q.current_revision'))
                ->join('leave_request_range_intents as i', 'i.revision_id', '=', 'r.id')->where('q.id', $plan['request_id'])
                ->lockForUpdate()->first(['q.id', 'q.request_key', 'q.status', 'q.leave_type', 'q.employee_id', 'q.requester_user_id',
                    'r.id as revision_id', 'r.revision', 'r.reservation_id', 'i.session_mode']);
            if ($r === null || (int) $r->requester_user_id === $actor
                || $this->plan($r, $plan['affected_dates'], $holidays, $plan['kind'], $plan['reason']) !== $plan) {
                throw new DomainException('Kes semakan berubah. Refresh preview dan sahkan semula.');
            }
            $case = DB::table('leave_calendar_review_cases')->insertGetId([
                'calendar_version_id' => $versionId, 'request_id' => $plan['request_id'], 'revision_id' => $plan['revision_id'],
                'actor_id' => $actor, 'kind' => $plan['kind'], 'reason' => $plan['reason'], 'before_units' => $plan['before_units'],
                'proposed_units' => $plan['proposed_units'], 'snapshot' => json_encode($plan, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            $draft = $plan['kind'] === 'DRAFT_RECALC';
            $this->notice($case, $plan['requester_user_id'], $draft ? 'CALENDAR_DRAFT_RECALC' : 'CALENDAR_REVIEW', $plan['request_key'],
                $draft ? 'Kalendar berubah. Draf pembetulan anda menggunakan sesi terkini apabila dihantar semula. Tiada tempahan aktif.'
                    : 'Pindaan kalendar memberi impak kepada permohonan anda. HR akan menyemak kes. Tiada debit atau refund automatik bagi kes ini.');
            if (! $draft) {
                User::permission('leave.calendar.manage')->where('status', 'ACTIVE')->chunkById(100, function ($users) use ($case, $plan): void {
                    foreach ($users as $user) {
                        if ($user->can('leave.reports.view') && (int) $user->id !== $plan['requester_user_id']) {
                            $this->notice($case, (int) $user->id, 'CALENDAR_REVIEW', $plan['request_key'], 'Kes rekonsiliasi kalendar memerlukan tindakan HR. Semak tab Kes rekonsiliasi pada versi pindaan.');
                        }
                    }
                });
            }
            AuditEvent::query()->create(['occurred_at' => now(), 'actor_id' => $actor, 'action_code' => 'leave.calendar.review_recorded',
                'target_ref' => 'leave_request:'.$plan['request_id'], 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'calendar_reconciliation', 'correlation_id' => 'calendar_review:'.$case]]);
        }
    }

    public function listing(int $versionId, int $actor, int $page): array
    {
        $base = DB::table('leave_calendar_review_cases as c')->join('leave_requests as q', 'q.id', '=', 'c.request_id')
            ->where('c.calendar_version_id', $versionId)->orderByDesc('c.id');
        $rows = $base->paginate(10, ['c.id', 'c.kind', 'c.reason', 'c.before_units', 'c.proposed_units', 'c.snapshot', 'c.created_at',
            'c.calendar_version_id', 'q.id as request_id', 'q.employee_id', 'q.leave_type', 'q.request_key', 'q.status as current_status', 'q.current_revision', 'q.attendance_review_required', 'q.requester_user_id'], 'page', $page);
        $canReviewUsage = User::query()->find($actor)?->can('leave.attendance.review') ?? false;
        return $rows->through(function ($r) use ($actor, $canReviewUsage): array {
            $snapshot = json_decode($r->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $actions = DB::table('leave_calendar_review_actions')->where('case_id', $r->id)->orderBy('id')
                ->get(['id', 'action', 'reference', 'note', 'created_at']);
            $latest = $actions->last();
            $closed = $latest !== null && in_array($latest->action, ['CLOSE_TERMINAL', 'RETAIN_ORIGINAL', 'RESOLVE_USAGE', 'RESOLVE_COMMITMENT'], true);
            $canAct = $r->kind !== 'DRAFT_RECALC' && ! $closed && (int) $r->requester_user_id !== $actor;
            $usage = $canReviewUsage ? app(CalendarActualUsageReview::class)->view($snapshot, $r, $canAct, $actions) : null;
            $refund = null;
            if ($canReviewUsage && $canAct) {
                try {
                    $plan = app(CalendarUsageRefundService::class)->plan($r, $snapshot, $r);
                    $refund = ['can_post' => true, 'reason' => null, 'token' => app(CalendarUsageRefundService::class)->token($plan),
                        'annual_units' => $plan['annual_units'], 'tabung_units' => $plan['tabung_units'],
                        'tabung_burn' => $plan['tabung_burn'], 'historical' => $plan['historical'], 'used_units' => $plan['used_units']];
                } catch (DomainException $e) {
                    $refund = ['can_post' => false, 'reason' => $e->getMessage()];
                }
            }
            $resolution = null;
            if ($canReviewUsage && $closed && $latest->action === 'RESOLVE_USAGE') {
                $stored = DB::table('leave_calendar_usage_resolutions')->where('case_id', $r->id)->first();
                if ($stored !== null) {
                    $posted = json_decode($stored->snapshot, true, flags: JSON_THROW_ON_ERROR);
                    $resolution = ['refund_id' => $stored->refund_id, 'annual_units' => $posted['annual_units'],
                        'tabung_units' => $posted['tabung_units'], 'tabung_burn' => $posted['tabung_burn'],
                        'historical' => $posted['historical'], 'used_units' => $posted['used_units'],
                        'created_at' => $stored->created_at];
                }
            }
            // Keep the action trace visible to calendar reviewers without exposing HR attendance evidence.
            if (! $canReviewUsage) {
                foreach ($actions as $action) {
                    if (in_array($action->action, ['VERIFY_USAGE', 'RESOLVE_USAGE'], true)) {
                        $action->reference = 'Akses semakan kehadiran diperlukan';
                        $action->note = 'Dapatan penggunaan sebenar direkodkan oleh HR.';
                    }
                }
            }
            return ['id' => (int) $r->id, 'key' => $r->request_key, 'kind' => $r->kind, 'reason' => $r->reason,
                'usage_review' => $usage, 'usage_refund' => $refund, 'usage_resolution' => $resolution,
                'status' => $r->kind === 'DRAFT_RECALC' ? 'INFORMATIONAL' : ($closed ? 'CLOSED' : ($latest?->action === 'VERIFY_USAGE' ? 'USAGE_RECORDED' : ($latest ? 'REFERRED' : 'OPEN'))),
                'original_status' => $snapshot['request_status'], 'current_status' => $r->current_status,
                'before_units' => (int) $r->before_units, 'proposed_units' => $r->proposed_units === null ? null : (int) $r->proposed_units,
                'affected_dates' => $snapshot['affected_dates'], 'slots' => $snapshot['slots'], 'actions' => $actions, 'can_act' => $canAct,
                'can_close_terminal' => $canAct && in_array($r->current_status, ['REJECTED', 'CANCELLED'], true) && ! $r->attendance_review_required,
                'can_retain' => $canAct && $r->kind === 'APPROVED_INCREASE' && $r->current_status === 'APPROVED'
                    && (int) $r->current_revision === $snapshot['revision']];
        })->toArray();
    }

    public function record(int $versionId, int $caseId, int $actor, array $data): void
    {
        $reference = trim($data['reference']); $note = trim($data['note']);
        if ($reference === '' || $note === '') throw new DomainException('Rujukan dan catatan tindakan diperlukan.');
        if (! app()->environment(['local', 'testing'])) abort(403);
        if (! in_array($data['action'], ['REFER', 'CLOSE_TERMINAL', 'RETAIN_ORIGINAL', 'VERIFY_USAGE', 'RESOLVE_USAGE'], true)) {
            throw new DomainException('Tindakan semakan tidak sah.');
        }
        DB::transaction(function () use ($versionId, $caseId, $actor, $data, $reference, $note): void {
            $user = User::query()->find($actor);
            if ($user === null || $user->status !== 'ACTIVE' || ! $user->can('leave.calendar.manage') || ! $user->can('leave.reports.view')) {
                throw new DomainException('Akses semakan HR diperlukan.');
            }
            if (in_array($data['action'], ['VERIFY_USAGE', 'RESOLVE_USAGE'], true) && ! $user->can('leave.attendance.review')) abort(403);
            if ($data['action'] !== 'VERIFY_USAGE' && ! empty($data['findings'])) {
                throw new DomainException('Dapatan sesi hanya untuk pengesahan penggunaan sebenar.');
            }
            if ($data['action'] === 'RESOLVE_USAGE') {
                foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard', 'office_assignment_guard'] as $guard) {
                    if (DB::table($guard)->where('id', 1)->lockForUpdate()->first() === null) throw new DomainException('Guard transaksi tidak tersedia.');
                }
            }
            $candidate = DB::table('leave_calendar_review_cases as c')->join('leave_requests as q', 'q.id', '=', 'c.request_id')
                ->where('c.id', $caseId)->where('c.calendar_version_id', $versionId)->first(['q.id', 'q.employee_id']);
            if ($candidate === null) abort(404);
            DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            $r = DB::table('leave_requests')->where('id', $candidate->id)->lockForUpdate()->first();
            $c = DB::table('leave_calendar_review_cases')->where('id', $caseId)->lockForUpdate()->first();
            if ($r === null || $c === null || (int) $r->requester_user_id === $actor || $c->kind === 'DRAFT_RECALC') {
                throw new DomainException('Semakan sendiri atau draf makluman tidak dibenarkan.');
            }
            $replay = DB::table('leave_calendar_review_actions')->where('operation_key', $data['operation_key'])->first();
            if ($replay !== null) {
                if ((int) $replay->case_id !== $caseId || (int) $replay->actor_id !== $actor || $replay->action !== $data['action']
                    || $replay->reference !== $reference || $replay->note !== $note) throw new DomainException('Kunci tindakan telah digunakan.');
                if ($data['action'] === 'VERIFY_USAGE') {
                    app(CalendarActualUsageReview::class)->assertReplay((int) $replay->id, $data['findings'] ?? []);
                }
                if ($data['action'] === 'RESOLVE_USAGE') {
                    $resolution = DB::table('leave_calendar_usage_resolutions')->where('action_id', $replay->id)->first();
                    if ($resolution === null || ! hash_equals($resolution->preview_token, (string) ($data['preview_token'] ?? ''))) throw new DomainException('Payload penyelesaian berubah.');
                }
                return;
            }
            if (DB::table('leave_calendar_review_actions')->where('case_id', $caseId)->whereIn('action', ['CLOSE_TERMINAL', 'RETAIN_ORIGINAL', 'RESOLVE_USAGE', 'RESOLVE_COMMITMENT'])->exists()) {
                throw new DomainException('Kes telah ditutup.');
            }
            $snapshot = json_decode($c->snapshot, true, flags: JSON_THROW_ON_ERROR);
            if ($data['action'] === 'CLOSE_TERMINAL' && (! in_array($r->status, ['REJECTED', 'CANCELLED'], true) || $r->attendance_review_required
                || DB::table('leave_reservations')->where('active_request_key', $r->request_key)->exists())) {
                throw new DomainException('Permohonan belum terminal atau semakan kehadiran/tempahan masih aktif.');
            }
            if ($data['action'] === 'RETAIN_ORIGINAL' && ($c->kind !== 'APPROVED_INCREASE' || $r->status !== 'APPROVED'
                || (int) $r->current_revision !== $snapshot['revision']
                || DB::table('leave_request_partial_cancellations')->where('request_id', $r->id)
                    ->whereIn('status', ['REQUESTED', 'HR_VERIFIED'])->exists())) {
                throw new DomainException('Keputusan kekal kelulusan asal hanya bagi kes penambahan sesi yang masih diluluskan.');
            }
            $refundPlan = null;
            if ($data['action'] === 'RESOLVE_USAGE') {
                $refundPlan = app(CalendarUsageRefundService::class)->plan($c, $snapshot, $r, true);
                if (! hash_equals(app(CalendarUsageRefundService::class)->token($refundPlan), (string) ($data['preview_token'] ?? ''))) {
                    throw new DomainException('Dapatan atau baki berubah. Refresh dan sahkan preview semula.');
                }
            }
            $usageRows = $data['action'] === 'VERIFY_USAGE'
                ? app(CalendarActualUsageReview::class)->prepare($snapshot, $r, $c, $data['findings'] ?? []) : [];
            $actionId = DB::table('leave_calendar_review_actions')->insertGetId(['case_id' => $caseId, 'actor_id' => $actor,
                'action' => $data['action'], 'reference' => $reference, 'note' => $note, 'operation_key' => $data['operation_key'],
                'observed_request_status' => $r->status, 'observed_revision' => $r->current_revision, 'created_at' => now()]);
            if ($data['action'] === 'VERIFY_USAGE') {
                app(CalendarActualUsageReview::class)->persist($actionId, $usageRows);
                // Notify without exposing confidential attendance details. One notice per case.
                if (! DB::table('leave_calendar_review_notices')->where('case_id', $caseId)
                    ->where('recipient_id', $r->requester_user_id)->where('event', 'CALENDAR_USAGE_RECORDED')->exists()) {
                    $this->notice($caseId, (int) $r->requester_user_id, 'CALENDAR_USAGE_RECORDED', $r->request_key,
                        'HR telah merekod dapatan penggunaan sebenar untuk pindaan kalendar. Kes masih terbuka; tiada pelarasan baki diposting melalui tindakan ini.');
                }
            } elseif ($data['action'] === 'RESOLVE_USAGE') {
                app(CalendarUsageRefundService::class)->post($c, $r, $actor, $actionId, $refundPlan);
                $this->notice($caseId, (int) $r->requester_user_id, 'CALENDAR_REVIEW_CLOSED', $r->request_key,
                    'Kes rekonsiliasi penggunaan sebenar selesai. Semak rekod baki dan kelulusan asal.');
            } elseif ($data['action'] !== 'REFER') {
                $this->notice($caseId, (int) $r->requester_user_id, 'CALENDAR_REVIEW_CLOSED', $r->request_key,
                    $data['action'] === 'RETAIN_ORIGINAL' ? 'HR mengekalkan kelulusan asal tanpa debit tambahan.' : 'Kes kalendar ditutup berdasarkan keputusan permohonan yang telah dimuktamadkan.');
            }
            AuditEvent::query()->create(['occurred_at' => now(), 'actor_id' => $actor, 'action_code' => 'leave.calendar.review_action',
                'target_ref' => 'leave_request:'.$r->id, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'calendar_reconciliation', 'correlation_id' => 'calendar_review:'.$caseId, 'reason_code' => $data['action']]]);
        }, 3);
    }

    private function notice(int $case, int $recipient, string $event, string $key, string $message): void
    {
        DB::table('leave_calendar_review_notices')->insert([
            'case_id' => $case, 'recipient_id' => $recipient, 'event' => $event, 'request_reference' => $key,
            'message' => $message, 'created_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s'),
        ]);
    }
}
