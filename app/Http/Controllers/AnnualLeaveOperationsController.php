<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Leave\AnnualLateReconciliationService;
use App\Services\Leave\AnnualLeaveYearEndPreview;
use App\Services\Leave\AnnualLeaveYearCloseService;
use App\Services\Leave\AnnualLeaveYearTransitionService;
use App\Services\Leave\ConfirmedVersionLookup;
use App\Services\Leave\LeaveRequestWorkflowService;
use App\Services\Leave\LedgerPostedTotals;
use App\Services\Leave\TabungCapacity;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AnnualLeaveOperationsController extends Controller
{
    public function ledger(Request $request): Response
    {
        $employee = DB::table('employees')->where('user_id', $request->user()->id)->first(['id', 'display_name']);
        abort_if($employee === null, 403);
        $year = $this->year($request);
        $annual = DB::table('leave_annual_accounts')->where('employee_id', $employee->id)->where('leave_year', $year)->value('id');
        $tabung = DB::table('leave_tabung_accounts')->where('employee_id', $employee->id)->value('id');
        $entries = DB::table('leave_ledger_entries')->where(function ($query) use ($annual, $tabung): void {
            $query->whereRaw('1 = 0');
            if ($annual !== null) {
                $query->orWhere('annual_account_id', $annual);
            }
            if ($tabung !== null) {
                $query->orWhere('tabung_account_id', $tabung);
            }
        })->orderByDesc('id')->paginate(25, ['id', 'annual_account_id', 'signed_half_day_units', 'kind', 'source_year', 'created_at'])->withQueryString();

        return Inertia::render('leave/Operations', [
            'access' => AnnualLeaveWorkflowController::capabilities($request->user()),
            'mode' => 'ledger', 'year' => $year, 'currentYear' => $this->currentYear(),
            'entries' => $entries, 'employeeName' => $employee->display_name,
            'balance' => $annual !== null && $tabung !== null ? app(LedgerPostedTotals::class)->forAccounts($annual, $tabung) : null,
        ]);
    }

    public function reports(Request $request): Response
    {
        $year = $this->year($request);
        $request->validate(['deficits_only' => ['sometimes', 'boolean']]);
        $historical = $year < $this->currentYear();
        $deficitsOnly = $historical && $request->boolean('deficits_only');
        $base = DB::table('leave_requests as request')
            ->join('leave_request_revisions as revision', function ($join): void {
                $join->on('revision.request_id', '=', 'request.id')->on('revision.revision', '=', 'request.current_revision');
            })
            ->where('revision.leave_year', $year);
        $summary = (clone $base)->groupBy('request.leave_type', 'request.status')
            ->orderBy('request.leave_type')->orderBy('request.status')
            ->select('request.leave_type', 'request.status')
            ->selectRaw('COUNT(*) AS request_count, SUM(CASE WHEN request.status = \'CANCELLED\' AND EXISTS (SELECT 1 FROM leave_calendar_pending_cases z WHERE z.old_revision_id=revision.id AND z.new_units=0) THEN 0 ELSE revision.requested_units - COALESCE((SELECT SUM(c.annual_units + c.tabung_units) FROM leave_calendar_approved_refunds c WHERE c.revision_id=revision.id),0) - COALESCE((SELECT SUM(c.reduced_units) FROM leave_calendar_commitment_reductions c WHERE c.revision_id=revision.id),0) END) AS units')->get();
        $reviews = (clone $base)->join('leave_attendance_reviews as review', 'review.revision_id', '=', 'revision.id')
            ->leftJoin('leave_reservations as reservation', 'reservation.id', '=', 'revision.reservation_id')
            ->join('employees as employee', 'employee.id', '=', 'request.employee_id')
            ->leftJoin('leave_attendance_review_outcomes as outcome', 'outcome.review_id', '=', 'review.id')
            ->orderByDesc('review.id')->paginate(25, ['review.id', 'review.review_code', 'review.opened_at',
                'employee.display_name', 'employee.employee_no', 'request.request_key', 'request.status',
                'employee.user_id as target_user_id', 'outcome.finding', 'outcome.created_at as recorded_at',
                'reservation.id as reservation_id', 'reservation.requested_units', 'reservation.annual_units', 'reservation.tabung_units', 'outcome.id as outcome_id',
                DB::raw("CASE WHEN review.review_code = 'LATE_AL_REJECTION' AND reservation.annual_units > 0 AND NOT EXISTS (SELECT 1 FROM leave_late_release_claims AS claim WHERE claim.reservation_id = reservation.id) THEN 1 ELSE 0 END AS legacy_missing_claim")], 'review_page')->withQueryString()
            ->through(function ($row) use ($request) {
                $row->can_record = (int) ($request->user()->can('leave.attendance.review')
                    && (int) $row->target_user_id !== (int) $request->user()->id
                    && $row->finding === null && $row->status === 'REJECTED');
                unset($row->target_user_id);
                return $row;
            });

        $reviewSlots = [];
        foreach ($reviews->items() as $row) {
            $row->partial_non_use_count = $row->outcome_id === null ? 0 : DB::table('leave_attendance_non_use_slots')
                ->where('outcome_id', $row->outcome_id)->count();
            if ($row->can_record && $row->review_code === 'LATE_AL_REJECTION' && ! $row->legacy_missing_claim
                && (int) $row->tabung_units === 0 && (int) $row->annual_units === (int) $row->requested_units
                && (int) $row->requested_units > 1) {
                $slots = DB::table('leave_reservation_slot_allocations')->where('reservation_id', $row->reservation_id)
                    ->where('allocation_bucket', 'ANNUAL')->where('leave_year', '<', $this->currentYear())
                    ->orderBy('leave_date')->orderBy('session_code')->get(['id', 'leave_date', 'session_code']);
                if ($slots->count() === (int) $row->requested_units) {
                    $reviewSlots[(string) $row->id] = $slots;
                }
            }
            unset($row->reservation_id, $row->requested_units, $row->annual_units, $row->tabung_units, $row->outcome_id);
        }

        $accounts = $this->accountRows($year)
            ->when($deficitsOnly, fn ($query) => $query->whereNotNull('annual.id')
                ->whereRaw('(SELECT COALESCE(SUM(entry.signed_half_day_units), 0) FROM leave_ledger_entries AS entry WHERE entry.annual_account_id = annual.id) < 0'))
            ->orderBy('employee.display_name')->orderBy('employee.id')
            ->paginate(25, pageName: 'balance_page')->withQueryString()
            ->through(function ($row) use ($historical) {
                $row->historical_deficit_units = null;
                $row->historical_projected_shortfall_units = null;
                $row->historical_closed = null;
                if ($row->annual_account_id !== null) {
                    $row->annual_pending = (int) $row->annual_pending + app(LedgerPostedTotals::class)->pendingHistoricalReviewUnits((int) $row->annual_account_id);
                    if ($historical) {
                        $posted = (int) $row->annual_posted;
                        $row->historical_deficit_units = max(0, -$posted);
                        $row->historical_projected_shortfall_units = max(0, (int) $row->annual_pending - $posted);
                        $row->historical_closed = (int) DB::table('leave_annual_year_closes')
                            ->where('annual_account_id', $row->annual_account_id)->exists();
                    }
                }
                unset($row->annual_account_id);
                return $row;
            });

        return Inertia::render('leave/Operations', [
            'access' => AnnualLeaveWorkflowController::capabilities($request->user()),
            'mode' => 'reports', 'year' => $year, 'currentYear' => $this->currentYear(),
            'summary' => $summary, 'reviews' => $reviews, 'accounts' => $accounts, 'reviewSlots' => $reviewSlots,
            'deficitsOnly' => $deficitsOnly,
        ]);
    }

    public function recordReviewOutcome(Request $request, int $review, AnnualLateReconciliationService $reconciliation): RedirectResponse
    {
        $data = $request->validate([
            'finding' => ['required', 'in:ABSENCE_CONFIRMED,ABSENCE_NOT_CONFIRMED,REFERRED,NO_ABSENCE_CONFIRMED,PARTIAL_NON_USE_CONFIRMED'],
            'unused_slots' => ['nullable', 'array'],
            'unused_slots.*' => ['required', 'integer', 'min:1', 'distinct'],
            'note' => ['required', 'string', 'max:1000'],
            'evidence_reference' => ['required', 'string', 'max:255'],
            'operation_key' => ['required', 'uuid'],
        ]);
        try {
        DB::transaction(function () use ($request, $review, $data, $reconciliation): void {
            $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->status === 'ACTIVE' && $actor->can('leave.attendance.review') && $actor->can('leave.reports.view'), 403);
            $case = DB::table('leave_attendance_reviews as review')
                ->join('leave_request_revisions as revision', 'revision.id', '=', 'review.revision_id')
                ->join('leave_requests as request', 'request.id', '=', 'revision.request_id')
                ->join('employees as employee', 'employee.id', '=', 'request.employee_id')
                ->where('review.id', $review)->lockForUpdate()
                ->first(['review.id', 'review.review_code', 'request.status', 'request.current_revision', 'revision.revision', 'employee.user_id']);
            abort_if($case === null, 404);
            abort_if((int) $case->user_id === (int) $actor->id, 403);
            if ($case->status !== 'REJECTED' || (int) $case->current_revision !== (int) $case->revision) {
                throw ValidationException::withMessages(['finding' => 'Kes bukan semakan penolakan revision semasa.']);
            }
            $unused = array_map('intval', $data['unused_slots'] ?? []);
            sort($unused, SORT_NUMERIC);
            $partial = $data['finding'] === 'PARTIAL_NON_USE_CONFIRMED';
            if (in_array($data['finding'], ['NO_ABSENCE_CONFIRMED', 'PARTIAL_NON_USE_CONFIRMED'], true) && $case->review_code !== 'LATE_AL_REJECTION') {
                throw ValidationException::withMessages(['finding' => 'Pengesahan sesi tidak digunakan hanya untuk AL lewat ditolak.']);
            }
            if (($partial && $unused === []) || (! $partial && $unused !== [])) {
                throw ValidationException::withMessages(['unused_slots' => 'Pilih sesi hanya bagi dapatan separa.']);
            }
            $payload = ['finding' => $data['finding'], 'note' => trim($data['note']), 'evidence_reference' => trim($data['evidence_reference'])];
            if ($payload['note'] === '' || $payload['evidence_reference'] === '') {
                throw ValidationException::withMessages(['note' => 'Catatan dan rujukan bukti diperlukan.']);
            }
            $existing = DB::table('leave_attendance_review_outcomes')->where('review_id', $review)->first();
            if ($existing !== null) {
                if ($existing->operation_key === $data['operation_key'] && (int) $existing->reviewer_id === (int) $actor->id
                    && $existing->finding === $payload['finding'] && $existing->note === $payload['note']
                    && $existing->evidence_reference === $payload['evidence_reference']
                    && DB::table('leave_attendance_non_use_slots')->where('outcome_id', $existing->id)
                        ->orderBy('allocation_id')->pluck('allocation_id')->map(fn ($id) => (int) $id)->all() === $unused) {
                    return;
                }
                throw ValidationException::withMessages(['finding' => 'Hasil semakan sudah direkodkan.']);
            }
            if (DB::table('leave_attendance_review_outcomes')->where('operation_key', $data['operation_key'])->exists()) {
                throw ValidationException::withMessages(['finding' => 'Rujukan operasi telah digunakan.']);
            }
            DB::table('leave_attendance_review_outcomes')->insert([
                'review_id' => $review, 'reviewer_id' => $actor->id, ...$payload,
                'operation_key' => $data['operation_key'], 'created_at' => now(),
            ]);
            if (in_array($payload['finding'], ['NO_ABSENCE_CONFIRMED', 'PARTIAL_NON_USE_CONFIRMED'], true)) {
                $reconciliation->reconcileAttendance($review, (int) $actor->id, $data['operation_key'], $unused);
            }
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $actor->id,
                'action_code' => 'hr.leave.attendance_review_recorded', 'target_ref' => 'leave_attendance_review:'.$review,
                'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'annual_leave_review', 'reason_code' => $payload['finding'], 'correlation_id' => $data['operation_key']],
            ]);
        }, 3);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['finding' => $exception->getMessage()]);
        }
        return back()->with('success', 'Hasil semakan HR direkodkan. Sesi AL lama yang disahkan tidak digunakan direkonsiliasi jika layak. Tiada perubahan gaji.');
    }

    public function yearEnd(Request $request, AnnualLeaveYearEndPreview $preview, LedgerPostedTotals $totals, AnnualLeaveYearCloseService $close, TabungCapacity $capacity): Response
    {
        $year = $this->year($request);
        $data = $request->validate(['employee' => ['nullable', 'integer', 'min:1'], 'cap' => ['nullable', 'integer', 'min:0', 'max:100000']]);
        $result = null;
        $employeeId = isset($data['employee']) ? (int) $data['employee'] : null;
        $cap = null;
        if ($employeeId !== null) {
            $cap = $capacity->confirmedCapFor($employeeId, $year + 1);
            if ($cap !== null && isset($data['cap']) && (int) $data['cap'] !== $cap) {
                throw ValidationException::withMessages(['cap' => 'Cap mesti sepadan dengan kelayakan disahkan tahun penerima.']);
            }
        }
        if ($employeeId !== null && $cap !== null) {
            $result = DB::transaction(function () use ($employeeId, $year, $cap, $preview, $totals): array {
                $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first(['id']);
                $annual = DB::table('leave_annual_accounts')->where('employee_id', $employeeId)->where('leave_year', $year)->lockForUpdate()->first(['id']);
                $tabung = DB::table('leave_tabung_accounts')->where('employee_id', $employeeId)->lockForUpdate()->first(['id']);
                if ($employee === null || $annual === null || $tabung === null) {
                    throw ValidationException::withMessages(['employee' => 'Akaun AL dan Tabung untuk pekerja ini diperlukan.']);
                }
                $posted = $totals->forAccounts($annual->id, $tabung->id);
                $hold = $totals->pendingAnnualUnits((int) $annual->id);

                return $preview->previewCloseTransfer($employeeId, $year, $posted['annual_half_day_units'], $hold,
                    $posted['tabung_half_day_units'], $cap);
            });
        }

        $eligibility = $employeeId !== null && $cap !== null && $request->user()->can('leave.year-end.post')
            ? $close->eligibility($employeeId, $year, $cap) : null;

        $receivingYear = $year + 1;
        $showRecovery = $request->user()->can('leave.year-end.post') && $request->user()->can('leave.entitlement.credit')
            && $request->user()->status === 'ACTIVE' && $request->user()->username !== null;
        $recoveryDisabledReason = match (true) {
            ! $showRecovery => null,
            $receivingYear > $this->currentYear() => 'Pemprosesan tersedia mulai 1 Januari '.$receivingYear.', 00:00 MYT.',
            $receivingYear < $this->currentYear() => 'Pemulihan hanya dibenarkan dalam tahun penerima semasa. Kes tahun lama memerlukan semakan HR.',
            DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'kutmb_hr_dev' => 'Pemulihan hanya tersedia pada pangkalan data development yang disahkan.',
            default => null,
        };
        $canRecover = $showRecovery && $recoveryDisabledReason === null;
        $prefix = 'leave_year_transition:'.$receivingYear.':';
        $latest = DB::table('audit_events')->where('action_code', 'hr.leave.year_transition')
            ->where('target_ref', 'like', $prefix.'%')->groupBy('target_ref')->selectRaw('MAX(id) AS id');
        $transitionQuery = DB::table('employees as employee')
            ->leftJoin('audit_events as transition', function ($join) use ($prefix, $latest): void {
                $join->on('transition.target_ref', '=', DB::raw("CONCAT('".$prefix."', employee.id)"))
                    ->whereIn('transition.id', $latest);
            })
            ->where('employee.service_start', '<=', sprintf('%04d-01-01', $receivingYear))
            ->where(fn ($q) => $q->whereNull('employee.service_end')->orWhere('employee.service_end', '>=', sprintf('%04d-01-01', $receivingYear)));
        $hasIncomplete = (clone $transitionQuery)
            ->where(fn ($q) => $q->whereNull('transition.outcome')->orWhere('transition.outcome', '<>', 'SUCCESS'))
            ->where(fn ($q) => $q->whereNull('employee.user_id')->orWhere('employee.user_id', '<>', $request->user()->id))
            ->exists();
        $bulkDisabledReason = $recoveryDisabledReason ?? ($hasIncomplete ? null : 'Tiada pekerja belum selesai yang boleh diproses oleh akaun ini.');
        $transitionCounts = (clone $transitionQuery)
            ->selectRaw("COALESCE(transition.outcome, 'NOT_RUN') AS outcome, COUNT(*) AS total")
            ->groupByRaw("COALESCE(transition.outcome, 'NOT_RUN')")->pluck('total', 'outcome')
            ->map(fn ($count): int => (int) $count)->all();
        $transitions = $transitionQuery->orderBy('employee.display_name')->orderBy('employee.id')
            ->paginate(20, ['employee.id', 'employee.employee_no', 'employee.display_name', 'employee.user_id', 'transition.outcome', 'transition.occurred_at', 'transition.metadata'], 'transition_page')
            ->withQueryString()->through(function ($row) use ($canRecover, $recoveryDisabledReason, $request): array {
                $metadata = json_decode($row->metadata ?? '{}', true);
                return ['id' => $row->id, 'employee_no' => $row->employee_no, 'display_name' => $row->display_name,
                    'outcome' => $row->outcome ?? 'NOT_RUN', 'occurred_at' => $row->occurred_at,
                    'reason' => $metadata['reason_code'] ?? null, 'source' => $metadata['source'] ?? null,
                    'can_recover' => $canRecover && $row->outcome !== 'SUCCESS' && (int) $row->user_id !== (int) $request->user()->id,
                    'recovery_disabled_reason' => match (true) {
                        $row->outcome === 'SUCCESS' => 'Transaksi sudah selesai.',
                        (int) $row->user_id === (int) $request->user()->id => 'Pemprosesan akaun sendiri tidak dibenarkan.',
                        default => $recoveryDisabledReason,
                    }];
            });

        return Inertia::render('leave/Operations', [
            'access' => AnnualLeaveWorkflowController::capabilities($request->user()),
            'transitions' => $transitions, 'transitionCounts' => $transitionCounts,
            'showManualClose' => $request->user()->can('leave.year-end.post'),
            'receivingYear' => $receivingYear,
            'showRecovery' => $showRecovery, 'canRecover' => $canRecover,
            'canRecoverAll' => $canRecover && $hasIncomplete, 'bulkRecoveryDisabledReason' => $bulkDisabledReason,
            'recoveryDisabledReason' => $recoveryDisabledReason, 'recoverySummary' => $request->session()->get('leave_year_recovery_summary'),
            'automationEnabled' => (bool) config('leave_automation.enabled'),
            'automationFirstYear' => (int) config('leave_automation.first_year'),
            'mode' => 'year-end', 'year' => $year, 'currentYear' => $this->currentYear(),
            'employees' => DB::table('employees')->orderBy('display_name')->get(['id', 'employee_no', 'display_name']),
            'selectedEmployee' => $employeeId, 'cap' => $cap, 'preview' => $result,
            'closeEligibility' => $eligibility,
        ]);
    }

    public function recoverYearEnd(Request $request, AnnualLeaveYearTransitionService $transition): RedirectResponse
    {
        $data = $request->validate([
            'receiving_year' => ['required', 'integer', 'in:'.$this->currentYear()],
            'scope' => ['required', 'in:employee,all'],
            'employee' => ['required_if:scope,employee', 'nullable', 'integer', 'min:1', 'prohibited_if:scope,all'],
            'reason' => ['required', 'string', 'max:100'],
            'acknowledged' => ['accepted'],
        ]);
        try {
            $summary = $transition->recover((int) $request->user()->id, (int) $data['receiving_year'],
                $data['scope'] === 'employee' ? (int) $data['employee'] : null, $data['reason']);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['recovery' => $exception->getMessage()]);
        }

        return redirect()->route('leave.annual.year-end', ['year' => (int) $data['receiving_year'] - 1])
            ->with('leave_year_recovery_summary', $summary);
    }

    public function postYearEnd(Request $request, AnnualLeaveYearCloseService $close): RedirectResponse
    {
        $data = $request->validate([
            'employee' => ['required', 'integer', 'min:1'], 'year' => ['required', 'integer', 'min:1900'],
            'cap' => ['required', 'integer', 'min:0', 'max:100000'],
            'annual' => ['required', 'integer'], 'pending' => ['required', 'integer', 'min:0'],
            'tabung' => ['required', 'integer', 'min:0'], 'transfer' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'], 'acknowledged' => ['accepted'],
        ]);
        try {
            $close->close($request->user()->id, (int) $data['employee'], (int) $data['year'], (int) $data['cap'], [
                'annual' => (int) $data['annual'], 'pending' => (int) $data['pending'],
                'tabung' => (int) $data['tabung'], 'transfer' => (int) $data['transfer'],
            ], $data['reason']);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['close' => $e->getMessage()]);
        }

        return back()->with('success', 'Pindahan tutup tahun direkodkan.');
    }

    public function record(Request $request): Response
    {
        $today = now('Asia/Kuala_Lumpur')->toDateString();

        return Inertia::render('leave/Operations', [
            'access' => AnnualLeaveWorkflowController::capabilities($request->user()),
            'mode' => 'record', 'year' => $this->currentYear(), 'currentYear' => $this->currentYear(), 'today' => $today,
            'employees' => DB::table('employees as employee')->join('users as user', 'user.id', '=', 'employee.user_id')
                ->where('user.status', 'ACTIVE')->whereNotNull('user.username')->where('user.id', '<>', $request->user()->id)
                ->where('employee.service_start', '<=', $today)
                ->where(fn ($query) => $query->whereNull('employee.service_end')->orWhere('employee.service_end', '>=', $today))
                ->orderBy('employee.display_name')->get(['employee.id', 'employee.employee_no', 'employee.display_name']),
        ]);
    }

    public function submitRecord(Request $request, LeaveRequestWorkflowService $workflow, ConfirmedVersionLookup $lookup): RedirectResponse
    {
        $data = $request->validate([
            'employee' => ['required', 'integer', 'min:1'], 'leave_type' => ['required', 'in:AL,EL'],
            'start' => ['required', 'date_format:Y-m-d'], 'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'session' => ['required', 'in:FULL,AM,PM'], 'reason' => ['nullable', 'string', 'max:1000', 'required_if:leave_type,EL'],
            'recording_reason' => ['required', 'string', 'max:1000'], 'consent_reference' => ['required', 'string', 'max:120'],
            'confirmed_at' => ['required', 'date_format:Y-m-d\TH:i'], 'consent_acknowledged' => ['accepted'], 'key' => ['required', 'uuid'],
        ]);
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $year = (int) substr($today, 0, 4);
        $firstYear = (int) substr($data['start'], 0, 4);
        $lastYear = (int) substr($data['end'], 0, 4);
        $isAnnual = $data['leave_type'] === 'AL';
        if (($isAnnual && ($data['start'] < $today || $firstYear < $year || $lastYear > $year + 1))
            || (! $isAnnual && ($data['end'] > $today || $firstYear !== $year || $lastYear !== $year))
            || ($data['session'] !== 'FULL' && $data['start'] !== $data['end'])) {
            throw ValidationException::withMessages(['start' => 'AL terhad kepada hari ini hingga akhir tahun hadapan; EL terhad kepada hari ini atau tarikh lampau tahun semasa. Separuh hari terhad kepada satu tarikh.']);
        }
        try {
            DB::transaction(function () use ($request, $data, $year, $workflow, $lookup): void {
                foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard', 'office_assignment_guard'] as $guard) {
                    if (DB::table($guard)->where('id', 1)->lockForUpdate()->first() === null) {
                        throw new DomainException('Konfigurasi cuti belum lengkap.');
                    }
                }
                $employee = DB::table('employees')->where('id', $data['employee'])->lockForUpdate()->first();
                if ($employee === null || $employee->user_id === null || (int) $employee->user_id === (int) $request->user()->id) {
                    throw new DomainException('Pilih pekerja lain yang telah link akaun pengguna.');
                }
                $slots = [];
                $last = \Carbon\CarbonImmutable::parse($data['end'], 'Asia/Kuala_Lumpur');
                for ($day = \Carbon\CarbonImmutable::parse($data['start'], 'Asia/Kuala_Lumpur'); $day <= $last; $day = $day->addDay()) {
                    $date = $day->toDateString();
                    try {
                        $schedule = $lookup->workingScheduleFor($date);
                        $calendar = $lookup->calendarFor($date);
                    } catch (\RuntimeException $exception) {
                        if ($exception instanceof \Illuminate\Database\QueryException) {
                            throw $exception;
                        }
                        throw new DomainException('Jadual kerja atau kalendar yang disahkan tidak tersedia untuk '.$date.'.', 0, $exception);
                    }
                    if (! in_array((int) $day->format('N'), $schedule->working_weekdays, true) || in_array($date, $calendar['holidays'], true)) {
                        continue;
                    }
                    foreach ($data['session'] === 'FULL' ? ['AM', 'PM'] : [$data['session']] as $session) {
                        $slots[] = ['date' => $date, 'session' => $session];
                    }
                }
                if ($slots === []) {
                    throw new DomainException('Tiada sesi bekerja dalam tempoh permohonan.');
                }

                // Use the first actual working session, not a holiday/weekend
                // entered as the range start. The balance engine validates every year.
                $anchorYear = (int) substr($slots[0]['date'], 0, 4);
                $query = DB::table('leave_annual_accounts as annual')
                    ->join('leave_annual_entitlement_confirmations as entitlement', 'entitlement.annual_account_id', '=', 'annual.id')
                    ->where('annual.employee_id', $employee->id)->where('annual.leave_year', $anchorYear);
                if ($anchorYear === $year) {
                    $query->join('leave_ledger_entries as credit', 'credit.annual_account_id', '=', 'annual.id')
                        ->where('credit.kind', 'annual_entitlement_credit')
                        ->whereColumn('credit.signed_half_day_units', 'entitlement.confirmed_half_day_units');
                }
                $annual = $query->value('annual.id');
                $tabung = DB::table('leave_tabung_accounts')->where('employee_id', $employee->id)->value('id');
                if ($annual === null || $tabung === null) {
                    throw new DomainException($anchorYear > $year
                        ? 'Kelayakan tahun hadapan pekerja perlu didaftarkan dan disahkan oleh HR.'
                        : 'Kelayakan tahun semasa pekerja perlu disahkan dan dikreditkan.');
                }
                $workflow->submitOnBehalf($request->user()->id, $employee->user_id, $annual, $tabung, $data['key'],
                    $data['leave_type'], $slots, $data['reason'] ?? null, $data['recording_reason'], $data['consent_reference'],
                    $data['confirmed_at'].':00+08:00',
                    ['start' => $data['start'], 'end' => $data['end'], 'session' => $data['session']]);
            }, 3);
        } catch (DomainException|\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['start' => $exception->getMessage()]);
        }

        return to_route('leave.annual.record')->with('success', 'Permohonan staf direkodkan dan dihantar untuk kelulusan.');
    }

    private function accountRows(int $year): \Illuminate\Database\Query\Builder
    {
        return DB::table('employees as employee')
            ->leftJoin('leave_annual_accounts as annual', fn ($join) => $join->on('annual.employee_id', '=', 'employee.id')->where('annual.leave_year', $year))
            ->leftJoin('leave_tabung_accounts as tabung', 'tabung.employee_id', '=', 'employee.id')
            ->leftJoin('leave_annual_entitlement_confirmations as entitlement', 'entitlement.annual_account_id', '=', 'annual.id')
            ->select('employee.id', 'employee.employee_no', 'employee.display_name', 'annual.id as annual_account_id', 'entitlement.confirmed_half_day_units')
            ->selectSub(DB::table('leave_ledger_entries')->whereColumn('annual_account_id', 'annual.id')->selectRaw('COALESCE(SUM(signed_half_day_units), 0)'), 'annual_posted')
            ->selectSub(DB::table('leave_ledger_entries')->whereColumn('tabung_account_id', 'tabung.id')->selectRaw('COALESCE(SUM(signed_half_day_units), 0)'), 'tabung_posted')
            ->selectRaw("(SELECT COALESCE(SUM(reservation.annual_units), 0) FROM leave_reservations AS reservation WHERE reservation.annual_account_id = annual.id AND reservation.status = 'ACTIVE' AND NOT EXISTS (SELECT 1 FROM leave_reservation_slot_allocations AS allocation WHERE allocation.reservation_id = reservation.id)) + (SELECT COALESCE(SUM(allocation.units), 0) FROM leave_reservation_slot_allocations AS allocation INNER JOIN leave_reservations AS reservation ON reservation.id = allocation.reservation_id WHERE allocation.annual_account_id = annual.id AND allocation.allocation_bucket = 'ANNUAL' AND reservation.status = 'ACTIVE') AS annual_pending" )
            ->selectSub(DB::table('leave_reservations')->whereColumn('tabung_account_id', 'tabung.id')->where('status', 'ACTIVE')->selectRaw('COALESCE(SUM(tabung_units), 0)'), 'tabung_pending');
    }

    private function year(Request $request): int
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'min:1900', 'max:'.($this->currentYear() + 1)]]);

        return (int) ($data['year'] ?? $this->currentYear());
    }

    private function currentYear(): int
    {
        return (int) now('Asia/Kuala_Lumpur')->format('Y');
    }
}
