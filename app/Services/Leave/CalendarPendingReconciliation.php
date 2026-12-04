<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use DateTimeImmutable;
use DateInterval;
use DomainException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Future pending AL, including current/next-year primary account changes. */
class CalendarPendingReconciliation
{
    private const PENDING = ['WAITING_UNIT_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_FINAL', 'WAITING_SECRETARY_FINAL'];

    public function plan(stdClass $draft, array $changedDates): array
    {
        $empty = ['plans' => [], 'approved_plans' => [], 'commitment_plans' => [], 'review_plans' => [], 'deadline_plans' => [], 'reason' => null];
        if ($changedDates === []) {
            return $empty;
        }
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $year = substr($today, 0, 4);
        try {
            $deadlinePlans = app(CalendarCorrectionDeadlineReconciliation::class)->plan($draft, $changedDates);
        } catch (DomainException $e) {
            return [...$empty, 'reason' => $e->getMessage()];
        }
        $active = DB::table('leave_requests as r')
            ->leftJoin('leave_request_revisions as rev', fn ($join) => $join->on('rev.request_id', '=', 'r.id')->on('rev.revision', '=', 'r.current_revision'))
            ->leftJoin('leave_request_range_intents as intent', 'intent.revision_id', '=', 'rev.id')
            ->whereNotIn('r.status', ['REJECTED', 'CANCELLED']);
        if ((clone $active)->whereNull('intent.revision_id')->exists()) {
            return [...$empty, 'reason' => 'Rekod aktif tanpa julat asal memerlukan semakan HR.'];
        }
        $rows = (clone $active)->where(function ($query) use ($changedDates): void {
                foreach ($changedDates as $date) {
                    $query->orWhere(fn ($range) => $range->where('intent.starts_on','<=',$date)->where('intent.ends_on','>=',$date));
                }
            })->orderBy('r.id')->get(['r.id', 'r.request_key', 'r.status', 'r.leave_type', 'r.current_step_order', 'r.attendance_review_required',
                'r.employee_id', 'r.requester_user_id', 'r.created_at as submitted_at', 'rev.id as revision_id', 'rev.revision', 'rev.reservation_id',
                'rev.reason', 'rev.is_short_notice_emergency', 'rev.notice_working_days_min', 'rev.notice_working_days_max',
                'intent.starts_on', 'intent.ends_on', 'intent.session_mode']);
        $unknownHistory = DB::table('leave_calendar_usage_snapshots as snapshot')
            ->join('leave_employee_history_markers as marker', 'marker.id', '=', 'snapshot.history_marker_id')
            ->leftJoin('leave_requests as r', 'r.request_key', '=', 'marker.request_key')
            ->whereIn('snapshot.leave_date', $changedDates)->whereNull('r.id')->exists();
        if ($unknownHistory) {
            return [...$empty, 'reason' => 'Sejarah pada tarikh pindaan tidak sepadan dengan permohonan yang diketahui.'];
        }
        // Historical revisions remain immutable. A live revision whose original range
        // does not intersect any changed date does not need a replacement reservation.
        // A recorded live session outside its original range is inconsistent, not harmless.
        $outsideIntent = (clone $active)->whereExists(function ($q) use ($changedDates): void {
            $q->selectRaw('1')->from('leave_request_days as day')
                ->whereColumn('day.revision_id','rev.id')->whereIn('day.leave_date',$changedDates)
                ->where(fn ($q) => $q->whereColumn('day.leave_date','<','intent.starts_on')->orWhereColumn('day.leave_date','>','intent.ends_on'));
        })->exists();
        if ($outsideIntent) {
            return [...$empty, 'reason' => 'Sesi semasa pada tarikh pindaan berada di luar julat asal. Semakan HR diperlukan.'];
        }
        $holidays = DB::table('leave_calendar_days')->where('calendar_version_id', $draft->id)->whereNull('cancelled_at')->whereNull('cancelled_by')->pluck('date')->all();
        $plans = [];
        $approved = [];
        $commitments = [];
        $reviews = [];
        foreach ($rows as $row) {
            $dates = array_values(array_filter($changedDates, fn ($date) => $date >= $row->starts_on && $date <= $row->ends_on));
            try {
                $working = array_filter($dates, function ($date): bool {
                    $schedule = app(ConfirmedVersionLookup::class)->workingScheduleFor($date);
                    return in_array((int) (new DateTimeImmutable($date))->format('N'), $schedule->working_weekdays, true);
                });
            } catch (\RuntimeException) {
                return [...$empty, 'reason' => 'Jadual bekerja pada tarikh pindaan tidak lengkap.'];
            }
            if ($working === [] && ! DB::table('leave_request_days')->where('revision_id',$row->revision_id)->whereIn('leave_date',$dates)->exists()) {
                continue; // Non-working dates with no recorded sessions cannot affect this request.
            }
            if ((int) $row->requester_user_id === (int) auth()->id()) {
                return [...$empty, 'reason' => 'Pindaan yang memberi impak kepada permohonan sendiri memerlukan pegawai HR lain.'];
            }
            if ($row->status === 'APPROVED' && $row->leave_type === 'AL') {
                try {
                    $openReview = DB::table('leave_calendar_review_cases as c')
                        ->where('c.request_id', $row->id)->where('c.kind', '!=', 'DRAFT_RECALC')
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('leave_calendar_review_actions as a')
                            ->whereColumn('a.case_id', 'c.id')->whereIn('a.action', ['CLOSE_TERMINAL', 'RETAIN_ORIGINAL', 'RESOLVE_USAGE', 'RESOLVE_COMMITMENT']))->exists();
                    if ($openReview) {
                        throw new DomainException('Kes rekonsiliasi terdahulu masih terbuka; semakan HR diperlukan sebelum sebarang refund automatik.');
                    }
                    if (DB::table('leave_annual_commitments')->where('reservation_id', $row->reservation_id)->where('status','COMMITTED')->exists()) {
                        $commitment = app(CalendarCommitmentReconciliation::class)->plan($row, $draft, $changedDates, $holidays);
                        if ($commitment !== null) $commitments[] = $commitment;
                        continue;
                    }
                    if ($row->starts_on < $draft->effective_from || $row->ends_on > $draft->effective_to) {
                        throw new DomainException('Julat cuti diluluskan melangkaui versi pindaan.');
                    }
                    $refund = app(CalendarApprovedReconciliation::class)->plan($row, $holidays, array_values(array_intersect($changedDates, $holidays)));
                    if ($refund !== null) $approved[] = $refund;
                } catch (DomainException $e) {
                    $reviews[] = app(CalendarReviewReconciliation::class)->plan($row, $dates, $holidays, 'APPROVED_REVIEW', $e->getMessage());
                }
                continue;
            }
            if (in_array($row->status, ['WAITING_CANCELLATION', 'IN_PROCESS_CANCELLATION'], true)) {
                $reviews[] = app(CalendarReviewReconciliation::class)->plan($row, $dates, $holidays, 'CANCELLATION_PENDING', 'Tunggu keputusan pembatalan sebelum rekonsiliasi baki.');
                continue;
            }
            if ($row->leave_type === 'EL' && $row->status === 'APPROVED') {
                $reviews[] = app(CalendarReviewReconciliation::class)->plan($row, $dates, $holidays, 'EL_REVIEW', 'Semakan HR terhadap EL dan penggunaan sebenar diperlukan; tiada perubahan baki automatik.');
                continue;
            }
            if ($row->status === 'DRAFT') {
                if (! DB::table('leave_reservations')->where('id', $row->reservation_id)->where('status', 'RELEASED')->exists()
                    || DB::table('leave_reservations')->where('active_request_key', $row->request_key)->exists()
                    || ! DB::table('leave_workflow_actions')->where('revision_id', $row->revision_id)->where('action_code', 'RETURN_FOR_CORRECTION')->exists()) {
                    return [...$empty, 'reason' => 'Draf tanpa bukti pelepasan pembetulan memerlukan semakan HR.'];
                }
                $reviews[] = app(CalendarReviewReconciliation::class)->plan($row, $dates, $holidays, 'DRAFT_RECALC', 'Draf menggunakan kalendar terkini semasa penghantaran semula; tiada tempahan aktif.');
                continue;
            }
            $el = $row->leave_type === 'EL';
            if (! in_array($row->leave_type, ['AL','EL'], true) || ! in_array($row->status, self::PENDING, true)
                || (int) $row->current_step_order < 1 || (bool) $row->attendance_review_required
                || ($el ? ($row->ends_on > $today || substr($row->starts_on, 0, 4) !== substr($row->ends_on, 0, 4)
                    || $row->ends_on > substr($row->submitted_at, 0, 10))
                    : ($row->starts_on <= $today
                    || ! in_array((int) substr($row->starts_on, 0, 4), [(int) $year, (int) $year + 1], true)
                    || ! in_array((int) substr($row->ends_on, 0, 4), [(int) $year, (int) $year + 1], true)))
                || ! in_array($row->session_mode, ['FULL','AM','PM'], true)) {
                return [...$empty, 'reason' => 'Permohonan melibatkan penggunaan sebenar, EL, status atau julat luar skop. Semakan HR diperlukan.'];
            }
            if ((int) $row->requester_user_id === (int) auth()->id()) {
                return [...$empty, 'reason' => 'Pindaan tidak boleh merekonsiliasi permohonan sendiri.'];
            }
            try {
                $supportHistory = self::supportHistory((int) $row->revision_id, (int) $row->current_step_order, $row->status);
            } catch (DomainException $e) {
                return [...$empty, 'reason' => $row->request_key.': '.$e->getMessage()];
            }
            $reservation = DB::table('leave_reservations')->where('id', $row->reservation_id)->where('status', 'ACTIVE')->first();
            if ($reservation === null || (int) $reservation->employee_id !== (int) $row->employee_id
                || $reservation->request_key !== $row->request_key || (int) $reservation->revision !== (int) $row->revision
                || ($el ? (int)$reservation->leave_year>(int)$year : ! in_array((int) $reservation->leave_year, [(int) $year, (int) $year + 1], true))) {
                return [...$empty, 'reason' => 'Reservation aktif tidak konsisten.'];
            }
            $old = DB::table('leave_request_days')->where('revision_id', $row->revision_id)->orderBy('leave_date')->orderBy('session_code')
                ->get(['leave_date', 'session_code'])->map(fn ($slot): array => ['date' => $slot->leave_date, 'session' => $slot->session_code])->all();
            $new = [];
            try {
                $end = new DateTimeImmutable($row->ends_on);
                for ($date = new DateTimeImmutable($row->starts_on); $date <= $end; $date = $date->add(new DateInterval('P1D'))) {
                    $value = $date->format('Y-m-d');
                    $lookup = app(ConfirmedVersionLookup::class);
                    $schedule = $lookup->workingScheduleFor($value);
                    // The amendment replaces only its own period. Other dates use their own confirmed version.
                    $dayHolidays = $value >= $draft->effective_from && $value <= $draft->effective_to
                        ? $holidays : $lookup->calendarFor($value)['holidays'];
                    if (in_array($value, $dayHolidays, true) || ! in_array((int) $date->format('N'), $schedule->working_weekdays, true)) {
                        continue;
                    }
                    foreach ($row->session_mode === 'FULL' ? ['AM', 'PM'] : [$row->session_mode] as $session) {
                        $new[] = ['date' => $value, 'session' => $session];
                    }
                }
            } catch (\RuntimeException) {
                return [...$empty, 'reason' => 'Jadual bekerja tidak lengkap.'];
            }
            if (count($old) !== (int) $reservation->requested_units || $old === []
                || (int) substr($old[0]['date'], 0, 4) !== (int) $reservation->leave_year
                || collect($old)->contains(fn ($slot) => $el ? ($slot['date'] > $today || (int)substr($slot['date'],0,4) !== (int)$reservation->leave_year) : $slot['date'] <= $today)
                || ($new === [] && array_diff(array_column($old, 'date'), $holidays) !== [])) {
                return [...$empty, 'reason' => 'Rekod asal tidak lengkap atau sebab sifar sesi tidak dapat disahkan.'];
            }
            $elChanges = [];
            $historicalEl = $el && (int)$reservation->leave_year < (int)$year;
            if ($el && $old !== $new) {
                try { CalendarPendingElEvidence::assertElapsed([...$old,...$new]); }
                catch (DomainException $e) { return [...$empty,'reason'=>$row->request_key.': '.$e->getMessage()]; }
                if ($new === []) {
                    return [...$empty, 'reason' => $row->request_key.': EL retrospektif menjadi sifar sesi; keputusan HR khusus diperlukan sebelum pembatalan terminal.'];
                }
                if (! auth()->user()?->can('leave.attendance.review')
                    || (!$historicalEl && DB::table('leave_annual_year_closes')->where('annual_account_id', $reservation->annual_account_id)->exists())) {
                    return [...$empty, 'reason' => 'Pengesahan penggunaan EL memerlukan pegawai HR berkuasa dan sumber yang sah.'];
                }
                if($historicalEl){
                    try{CalendarPendingElEvidence::assertHistoricalSource($reservation,$old,$new);}
                    catch(DomainException $e){return [...$empty,'reason'=>$row->request_key.': '.$e->getMessage()];}
                }
                $elChanges = CalendarPendingElEvidence::requirements($old, $new, (int) $row->id, $row->request_key);
            }
            $primaryYear = $new === [] ? (int) $reservation->leave_year : (int) substr($new[0]['date'], 0, 4);
            $primaryAccounts = DB::table('leave_annual_accounts')->where('employee_id', $row->employee_id)
                ->where('leave_year', $primaryYear)->pluck('id');
            if ($primaryAccounts->count() !== 1) {
                return [...$empty, 'reason' => $row->request_key.': Akaun AL bagi tahun sesi pertama tidak lengkap.'];
            }
            $primaryId = (int) $primaryAccounts->first();
            if ($new === [] && $primaryId !== (int) $reservation->annual_account_id) {
                return [...$empty, 'reason' => 'Akaun asal pembatalan sifar hari tidak sepadan.'];
            }
            // The old reservation preserves its account. The case account authorizes the new reservation.
            $plans[] = ['request' => (array) $row, 'annual_id' => $primaryId, 'primary_year' => $primaryYear,
                'old_annual_id' => (int) $reservation->annual_account_id, 'old_primary_year' => (int) $reservation->leave_year,
                'tabung_id' => (int) $reservation->tabung_account_id, 'old' => $old, 'new' => $new, 'support_history' => $supportHistory, 'el_changes' => $elChanges, 'historical_el'=>$historicalEl];
        }
        try { $approved=app(CalendarApprovedReconciliation::class)->project($approved); }
        catch (DomainException $e) { return [...$empty,'reason'=>$e->getMessage()]; }
        return ['plans' => $plans, 'approved_plans' => $approved, 'commitment_plans' => $commitments, 'review_plans' => $reviews, 'deadline_plans' => $deadlinePlans, 'reason' => null];
    }

    public function apply(int $versionId, int $actorId, array $plans, array $elEvidence = []): void
    {
        if (DB::transactionLevel() < 1 || (int) auth()->id() !== $actorId) {
            throw new DomainException('Calendar activation transaction and authenticated actor are required.');
        }
        $balance = app(LeaveBalanceTransactionService::class);
        foreach ($plans as $plan) {
            if ($plan['old'] === $plan['new']) {
                continue;
            }
            $r = $plan['request'];
            DB::table('employees')->where('id', $r['employee_id'])->lockForUpdate()->first();
            $request = DB::table('leave_requests')->where('id', $r['id'])->lockForUpdate()->first();
            if ($request === null || $request->status !== $r['status'] || (int) $request->current_revision !== (int) $r['revision']
                || (int) $request->current_step_order !== (int) $r['current_step_order'] || (bool) $request->attendance_review_required
                || self::supportHistory((int) $r['revision_id'], (int) $request->current_step_order, $request->status) !== $plan['support_history']) {
                throw new DomainException('Permohonan berubah semasa rekonsiliasi. Muat semula pratonton.');
            }
            $route = $plan['new'] === [] ? [] : app(LeaveApprovalAssignmentResolver::class)
                ->resolveForEmployee((int) $r['requester_user_id'], (int) $r['employee_id'], count($plan['new']), $plan['new']);
            $caseId = DB::table('leave_calendar_pending_cases')->insertGetId([
                'calendar_version_id' => $versionId, 'request_id' => $r['id'], 'old_revision_id' => $r['revision_id'],
                'old_reservation_id' => $r['reservation_id'], 'actor_id' => $actorId,
                'annual_account_id' => $plan['annual_id'], 'tabung_account_id' => $plan['tabung_id'],
                'new_slots_hash' => hash('sha256', json_encode($plan['new'], JSON_THROW_ON_ERROR)),
                'new_units' => count($plan['new']), 'created_at' => now(),
            ]);
            if ($r['leave_type'] === 'EL') {
                app(CalendarPendingElEvidence::class)->record($caseId, $actorId, $plan, $elEvidence[$r['id']] ?? []);
            }
            $key = 'calendar:'.$caseId;
            $balance->release($actorId, (int) $r['reservation_id'], 'CALENDAR_RECONCILIATION', $key.':release', null, false, $caseId);
            if ($plan['new'] === []) {
                DB::table('leave_requests')->where('id', $r['id'])->update([
                    'status' => 'CANCELLED', 'current_step_order' => null, 'updated_at' => now(),
                ]);
                $recipients = DB::table('leave_effective_approval_steps')->where('revision_id', $r['revision_id'])
                    ->pluck('assignee_user_id')->map(fn ($id) => (int) $id)
                    ->merge(array_column($plan['support_history'], 'actor_id'))->push((int) $r['requester_user_id'])->unique();
                foreach ($recipients as $recipient) {
                    $this->notify($caseId, (int) $recipient, 'CALENDAR_ZERO_CANCELLED', $r['request_key'],
                        'Dibatalkan oleh Sistem: pindaan kalendar menjadikan permohonan sifar hari. Tempahan baki dilepaskan; tiada debit atau refund. Keputusan sokongan terdahulu kekal dalam sejarah.');
                }
                AuditEvent::query()->create([
                    'occurred_at' => now(), 'actor_id' => $actorId, 'action_code' => 'leave.calendar.zero_cancelled',
                    'target_ref' => 'leave_request:'.$r['id'], 'outcome' => 'SUCCESS',
                    'metadata' => ['source' => 'calendar_reconciliation', 'correlation_id' => $key, 'reason_code' => 'CALENDAR_ZERO_SESSIONS'],
                ]);
                continue;
            }
            $number = (int) $r['revision'] + 1;
            $reservation = $balance->reserve($actorId, $r['request_key'], $number, $plan['annual_id'], $plan['tabung_id'], $plan['new'], $key.':reserve', null, $caseId);
            if ($plan['historical_el'] && ((int)$reservation['annual_units']!==count($plan['new'])||(int)$reservation['tabung_units']!==0)) {
                throw new DomainException('Tempahan pengganti EL tahun lama mesti mengekalkan sumber AL asal.');
            }
            if ((int) $reservation['leave_year'] !== $plan['primary_year']) {
                throw new DomainException('Tahun sumber reservation baharu tidak sepadan.');
            }
            $revisionId = DB::table('leave_request_revisions')->insertGetId([
                'request_id' => $r['id'], 'revision' => $number, 'leave_year' => $plan['primary_year'],
                'requested_units' => count($plan['new']), 'reason' => $r['reason'], 'reservation_id' => $reservation['reservation_id'],
                'created_by' => $actorId, 'created_at' => now(), 'is_short_notice_emergency' => $r['is_short_notice_emergency'],
                'notice_working_days_min' => $r['notice_working_days_min'], 'notice_working_days_max' => $r['notice_working_days_max'],
            ]);
            DB::table('leave_request_range_intents')->insert([
                'revision_id' => $revisionId, 'starts_on' => $r['starts_on'], 'ends_on' => $r['ends_on'],
                'session_mode' => $r['session_mode'], 'created_at' => now(),
            ]);
            DB::table('leave_request_days')->insert(array_map(fn ($slot) => [
                'revision_id' => $revisionId, 'leave_date' => $slot['date'], 'session_code' => $slot['session'], 'created_at' => now(),
            ], $plan['new']));
            DB::table('leave_approval_steps')->insert(array_map(fn ($step) => ['revision_id' => $revisionId, ...$step, 'created_at' => now()], $route));
            DB::table('leave_calendar_pending_results')->insert([
                'case_id' => $caseId, 'new_revision_id' => $revisionId, 'created_at' => now(),
            ]);
            DB::table('leave_requests')->where('id', $r['id'])->update([
                'current_revision' => $number, 'current_step_order' => 1,
                'status' => app(LeaveWorkflowTransitionPlanner::class)->statusForStage($route[0]['stage_code']), 'updated_at' => now(),
            ]);
            $this->notify($caseId, (int) $r['requester_user_id'], 'CALENDAR_RECALCULATED', $r['request_key'],
                'Jumlah cuti anda dikira semula daripada '.(count($plan['old']) / 2).' kepada '.(count($plan['new']) / 2).' hari selepas pindaan kalendar.'
                .($plan['old_primary_year'] !== $plan['primary_year'] ? ' Tahun akaun utama berubah daripada '.$plan['old_primary_year'].' kepada '.$plan['primary_year'].'.' : '')
                .' Semak Permohonan Saya.');
            $this->notify($caseId, (int) $route[0]['assignee_user_id'], 'CALENDAR_ACTION_REQUIRED', $r['request_key'],
                'Permohonan cuti telah dikira semula selepas pindaan kalendar. Semak tindakan dalam Sokongan & Kelulusan.');
            $previousRecipients = DB::table('leave_effective_approval_steps')->where('revision_id', $r['revision_id'])
                ->where('step_order', '<=', $r['current_step_order'])->pluck('assignee_user_id')->map(fn ($id) => (int) $id)
                ->merge(array_column($plan['support_history'], 'actor_id'))->unique();
            foreach ($previousRecipients as $previousRecipient) {
                if ((int) $previousRecipient !== (int) $route[0]['assignee_user_id']
                    && (int) $previousRecipient !== (int) $r['requester_user_id']) {
                    $this->notify($caseId, (int) $previousRecipient, 'CALENDAR_ACTION_REASSIGNED', $r['request_key'],
                        'Versi terdahulu telah diganti selepas pindaan kalendar. Sokongan terdahulu kekal dalam sejarah; tindakan baharu mengikut laluan semasa.');
                }
            }
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $actorId, 'action_code' => 'leave.calendar.pending_reconciled',
                'target_ref' => 'leave_request:'.$r['id'], 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'calendar_reconciliation', 'correlation_id' => $key],
            ]);
        }
    }

    /** A later pending stage is supported only when each previous stage has one real support decision. */
    public static function supportHistory(int $revisionId, int $currentStep, string $status): array
    {
        $route = DB::table('leave_approval_steps')->where('revision_id', $revisionId)->orderBy('step_order')->get();
        $step = $route->firstWhere('step_order', $currentStep);
        if ($currentStep < 1 || $step === null
            || app(LeaveWorkflowTransitionPlanner::class)->statusForStage($step->stage_code) !== $status) {
            throw new DomainException('Peringkat kelulusan semasa tidak sepadan dengan laluan asal.');
        }
        $actions = DB::table('leave_workflow_actions as a')->join('leave_approval_steps as s', 's.id', '=', 'a.approval_step_id')
            ->where('a.revision_id', $revisionId)->orderBy('s.step_order')
            ->get(['a.id', 'a.actor_id', 'a.assignment_id', 'a.action_code', 'a.payload_hash', 's.step_order', 's.is_final']);
        if ($actions->count() !== $currentStep - 1) {
            throw new DomainException('Sejarah sokongan terdahulu tidak lengkap.');
        }
        foreach ($actions as $i => $action) {
            if ((int) $action->step_order !== $i + 1 || (bool) $action->is_final
                || ! in_array($action->action_code, ['SUPPORT', 'NOT_SUPPORT'], true)) {
                throw new DomainException('Keputusan terdahulu bukan sokongan yang sah bagi peringkat semasa.');
            }
        }
        return $actions->map(fn ($action) => (array) $action)->all();
    }

    private function notify(int $caseId, int $recipient, string $event, string $reference, string $message): void
    {
        DB::table('leave_calendar_notices')->insert([
            'case_id' => $caseId, 'recipient_id' => $recipient, 'event' => $event,
            'request_reference' => $reference, 'message' => $message,
            'created_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s'),
        ]);
    }
}
