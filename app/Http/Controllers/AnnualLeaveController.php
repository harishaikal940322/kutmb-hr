<?php

namespace App\Http\Controllers;

use App\Services\Leave\AnnualEntitlementCalculator;
use App\Services\Leave\AnnualEntitlementCreditService;
use App\Services\Leave\AnnualEntitlementRateResolver;
use App\Services\Leave\BalanceProjection;
use App\Services\Leave\LedgerPostedTotals;
use App\Services\Leave\NewHireEntitlementEligibility;
use App\Services\Leave\PromotionEntitlementAdjustmentService;
use App\Services\Leave\TabungCapacity;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AnnualLeaveController extends Controller
{
    public function __invoke(Request $request, AnnualLeaveWorkflowController $workflow, LedgerPostedTotals $totals, BalanceProjection $projection, PromotionEntitlementAdjustmentService $promotions): Response
    {
        $user = $request->user();
        $access = AnnualLeaveWorkflowController::capabilities($user);
        abort_unless($access['module'], 403);

        $sections = $access['sections'];
        $canView = in_array('staff', $sections, true);
        $workflowSections = array_values(array_diff($sections, ['staff']));
        $section = $request->query('section');
        abort_if($section !== null && (! is_string($section) || ! in_array($section, $sections, true)), 403);
        $section ??= $request->query('view') === 'workflow'
            ? ($workflowSections[0] ?? ($canView ? 'staff' : null))
            : ($canView ? 'staff' : ($workflowSections[0] ?? null));

        if ($section !== 'staff') {
            return Inertia::render('leave/AnnualLeave', [
                'access' => $access,
                'section' => $section,
                'workspace' => $section === null ? null : $workflow->workspace($user->id, $totals, $projection, $access),
            ]);
        }

        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $currentYear = (int) substr($today, 0, 4);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:'.($currentYear + 1)],
        ]);
        $search = trim($filters['search'] ?? '');
        $year = (int) ($filters['year'] ?? $currentYear);

        $employees = DB::table('employees')
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('employee_no', 'like', '%'.$search.'%')
                ->orWhere('display_name', 'like', '%'.$search.'%')))
            ->orderBy('display_name')->orderBy('id')
            ->paginate(20, ['id', 'employee_no', 'display_name', 'service_start', 'confirmation_date', 'service_end'])
            ->appends(['search' => $search, 'year' => $year]);
        $ids = $employees->getCollection()->pluck('id');
        $assignments = DB::table('employee_assignments')
            ->join('organization_units', 'organization_units.id', '=', 'employee_assignments.unit_id')
            ->join('employment_categories', 'employment_categories.id', '=', 'employee_assignments.category_id')
            ->whereIn('employee_assignments.employee_id', $ids)
            ->where('effective_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->get(['employee_assignments.employee_id', 'organization_units.name as unit', 'employment_categories.name as category'])
            ->groupBy('employee_id');
        // Snapshot date for display only, not an approved annual award cutoff.
        $rateDate = $year === $currentYear ? $today : ($year > $currentYear ? sprintf('%04d-01-01', $year) : sprintf('%04d-12-31', $year));
        $rateAssignments = DB::table('employee_assignments')
            ->join('employment_categories', 'employment_categories.id', '=', 'employee_assignments.category_id')
            ->whereIn('employee_assignments.employee_id', $ids)
            ->where('effective_from', '<=', $rateDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $rateDate))
            ->get(['employee_assignments.employee_id', 'employment_categories.code as category_code'])
            ->groupBy('employee_id');
        $rateResolver = app(AnnualEntitlementRateResolver::class);

        $accounts = DB::table('leave_annual_accounts as annual')
            ->leftJoin('leave_annual_entitlement_confirmations as confirmation', function ($join): void {
                $join->on('confirmation.annual_account_id', '=', 'annual.id')
                    ->on('confirmation.employee_id', '=', 'annual.employee_id')
                    ->on('confirmation.leave_year', '=', 'annual.leave_year');
            })
            ->whereIn('annual.employee_id', $ids)->where('annual.leave_year', $year)
            ->select(['annual.employee_id', 'confirmation.id as confirmation_id', 'confirmation.leave_year', 'confirmation.confirmed_half_day_units', 'confirmation.eligibility_effective_on', 'confirmation.prorata_annual_units', 'confirmation.created_at as confirmed_at'])
            ->selectRaw("EXISTS (SELECT 1 FROM leave_ledger_entries AS entry WHERE entry.annual_account_id = annual.id AND entry.kind = 'annual_entitlement_credit' AND entry.signed_half_day_units = confirmation.confirmed_half_day_units) AS credited")
            ->get()->keyBy('employee_id');

        $tabungBalances = DB::table('leave_tabung_accounts as tabung')
            ->whereIn('tabung.employee_id', $ids)
            ->select('tabung.employee_id')
            ->selectSub(DB::table('leave_ledger_entries')->whereColumn('tabung_account_id', 'tabung.id')
                ->selectRaw('COALESCE(SUM(signed_half_day_units), 0)'), 'posted_units')
            ->get()->keyBy('employee_id');
        $promotionAdjustments = $year === $currentYear
            ? DB::table('leave_balance_adjustments')->whereIn('employee_id', $ids)->where('leave_year', $year)
                ->where('bucket', 'AL')->where('reason', 'like', 'CT-DEC-033 promosi%')->where('status', 'APPROVED')
                ->get(['employee_id', 'signed_units'])->groupBy('employee_id')
            : collect();
        $capacity = app(TabungCapacity::class);

        $employees->through(function ($employee) use ($assignments, $accounts, $today, $rateDate, $rateAssignments, $rateResolver, $tabungBalances, $promotionAdjustments, $capacity, $user, $promotions, $year, $currentYear): array {
            $inService = $employee->service_start <= $today
                && ($employee->service_end === null || $employee->service_end >= $today);
            $current = $assignments->get($employee->id, collect());
            $assignment = $inService && $current->count() === 1 ? $current->first() : null;
            $account = $accounts->get($employee->id);
            $units = $account?->confirmed_half_day_units;
            $rateAssignment = $rateAssignments->get($employee->id, collect());
            $promotionUnits = (int) $promotionAdjustments->get($employee->id, collect())->sum('signed_units');
            $rate = $rateResolver->resolve($employee->service_start, $employee->confirmation_date, $employee->service_end,
                $rateAssignment->count() === 1 ? $rateAssignment->first()->category_code : null, $rateDate);

            $capRate = $capacity->confirmedRateFor((int) $employee->id, (int) substr($rateDate, 0, 4));
            $creditReason = null;
            $newHire = $employee->service_start > sprintf('%04d-01-01', (int) substr($rateDate, 0, 4))
                && substr($employee->service_start, 0, 4) === substr($rateDate, 0, 4);
            if ($account?->credited) {
                $creditReason = 'Kelayakan telah dikreditkan.';
            } elseif ($units === null) {
                $creditReason = 'Sahkan kelayakan dahulu.';
            } elseif ($newHire || $account?->eligibility_effective_on !== null) {
                try {
                    if (DB::table('employees')->where('id', $employee->id)->where('user_id', $user->id)->exists()) {
                        throw new DomainException('Pengkreditan akaun sendiri tidak dibenarkan.');
                    }
                    app(NewHireEntitlementEligibility::class)->assertDue($employee, $account, $today);
                } catch (DomainException $e) {
                    $creditReason = $e->getMessage();
                }
            } elseif ($today !== substr($rateDate, 0, 4).'-01-01') {
                $creditReason = 'Gunakan Tutup Tahun & Kredit Tahunan untuk pemulihan selepas 1 Januari.';
            }

            return [
                'id' => (int) $employee->id,
                'employee_no' => $employee->employee_no,
                'display_name' => $employee->display_name,
                'service_start' => $employee->service_start,
                'confirmation_date' => $employee->confirmation_date,
                'service_end' => $employee->service_end,
                'employment_status' => $employee->service_start > $today ? 'FUTURE' : ($inService ? 'ACTIVE' : 'ENDED'),
                'assignment_status' => ! $inService ? 'NOT_APPLICABLE' : ($assignment !== null ? 'CURRENT' : 'REVIEW'),
                'unit' => $assignment?->unit,
                'category' => $assignment?->category,
                'confirmed_half_day_units' => $units === null ? null : (int) $units,
                'promotion_adjustment_units' => $promotionUnits,
                'entitlement_status' => $account === null ? 'NO_ACCOUNT' : ($units === null ? 'UNCONFIRMED' : ($account->credited ? 'CREDITED' : 'CONFIRMED')),
                'confirmed_at' => $units === null ? null : $account->confirmed_at,
                'new_hire' => $newHire,
                'eligibility_effective_on' => $account?->eligibility_effective_on,
                'prorata_annual_units' => $account?->prorata_annual_units,
                'credit_disabled_reason' => $creditReason,
                'rate_suggestion' => $rate,
                'tabung_cap_effective_from' => $capRate?->effective_from,
                'tabung_capacity' => $capacity->snapshot($capRate === null ? null : (int) $capRate->annual_rate_units,
                    $tabungBalances->has($employee->id) ? (int) $tabungBalances->get($employee->id)->posted_units : null),
                'promotion_adjustment' => $year === $currentYear ? $promotions->preview((int) $user->id, (int) $employee->id) : [
                    'available' => false, 'reason' => 'Pelarasan promosi hanya disediakan untuk tahun semasa.', 'year' => $currentYear,
                    'effective_on' => null, 'old_rate_units' => null, 'new_rate_units' => null, 'prorated_units' => null,
                    'adjustment_units' => null, 'adjustment_status' => null, 'existing_adjustment_id' => null, 'summary' => null,
                ],
            ];
        });

        return Inertia::render('leave/Entitlements', [
            'employees' => $employees,
            'filters' => ['search' => $search, 'year' => $year],
            'currentYear' => $currentYear,
            'asOf' => $today,
            'access' => $access,
            'canCreditEntitlement' => $user->can('leave.entitlement.credit'),
            'canConfirmEntitlement' => $year >= $currentYear && $user->can('leave.entitlement.confirm'),
            'canManageEmployees' => $user->can('hr.employees.view'),
            'canPreparePromotionAdjustment' => $user->can('leave.adjustment.prepare'),
        ]);
    }

    public function preparePromotionAdjustment(Request $request, int $employee, PromotionEntitlementAdjustmentService $promotions): RedirectResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:120']]);
        try {
            $result = $promotions->prepare((int) $request->user()->id, $employee, $data['reference']);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['promotion' => $exception->getMessage()]);
        }

        return back()->with('success', 'Cadangan top-up promosi direkod untuk pengesahan HR bebas (rujukan pelarasan '.$result['adjustment_id'].').');
    }

    public function previewNewHireProrata(Request $request, int $employee, AnnualEntitlementCalculator $calculator): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:1900', 'max:'.((int) now('Asia/Kuala_Lumpur')->format('Y') + 1)],
            'annual_units' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
        $record = DB::table('employees')->where('id', $employee)->first(['service_start', 'service_end']);
        abort_if($record === null, 404);

        try {
            $result = $calculator->calculate($record->service_start, $record->service_end, (int) $data['year'], (int) $data['annual_units']);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['annual_units' => $exception->getMessage()]);
        }

        return response()->json($result, headers: ['Cache-Control' => 'private, no-store']);
    }

    public function confirmTabungRate(Request $request, int $employee, TabungCapacity $capacity): RedirectResponse
    {
        $year = (int) now('Asia/Kuala_Lumpur')->format('Y');
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:'.$year, 'max:'.($year + 1)],
            'units' => ['required', 'integer', 'min:1', 'max:100000'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:120'],
            'confirmation_type' => ['nullable', 'string', 'in:annual,promotion,service,correction,other'],
            'document_reference' => ['nullable', 'string', 'max:40'],
            'confirmation_notes' => ['nullable', 'string', 'max:100'],
            'key' => ['required', 'uuid'],
        ]);
        // Keep the existing immutable reference and legacy callers compatible.
        // Structured submissions must provide both a category and an explanation.
        $structured = $request->hasAny(['confirmation_type', 'document_reference', 'confirmation_notes']);
        if ($structured) {
            $labels = [
                'annual' => 'Penetapan tahunan',
                'promotion' => 'Kenaikan pangkat',
                'service' => 'Tempoh perkhidmatan',
                'correction' => 'Pembetulan rekod',
                'other' => 'Lain-lain',
            ];
            $type = $data['confirmation_type'] ?? null;
            $notes = trim($data['confirmation_notes'] ?? '');
            $document = trim($data['document_reference'] ?? '');
            $errors = [];
            if ($type === null) {
                $errors['confirmation_type'] = 'Pilih jenis pengesahan.';
            }
            if ($notes === '') {
                $errors['confirmation_notes'] = 'Nyatakan sebab pengesahan kadar.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $reference = $labels[$type].($document !== '' ? ' | Ruj: '.$document : '').' | Catatan: '.$notes;
        } else {
            $reference = trim($data['reference'] ?? '');
        }
        if ($reference === '' || strlen($reference) > 120) {
            throw ValidationException::withMessages([
                $structured ? 'confirmation_notes' : 'reference' => 'Ringkaskan rujukan dan catatan; jumlah rekod pengesahan mestilah 1 hingga 120 bait.',
            ]);
        }
        $annualId = DB::table('leave_annual_accounts')->where('employee_id', $employee)
            ->where('leave_year', $data['year'])->value('id');
        if ($annualId === null) {
            throw ValidationException::withMessages(['units' => 'Sahkan kelayakan AL dahulu.']);
        }
        try {
            $capacity->confirmRate($request->user()->id, (int) $annualId, $data['effective_from'],
                (int) $data['units'], $reference, $data['key']);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['units' => $exception->getMessage()]);
        }

        return back();
    }

    public function credit(Request $request, int $employee, AnnualEntitlementCreditService $entitlements): RedirectResponse
    {
        $today = now('Asia/Kuala_Lumpur');
        $data = $request->validate(['year' => ['nullable', 'integer', 'in:'.$today->year]]);
        $confirmation = DB::table('leave_annual_entitlement_confirmations')
            ->where('employee_id', $employee)->where('leave_year', $data['year'] ?? $today->year)->first();
        abort_if($confirmation === null, 404);

        try {
            if ($confirmation->eligibility_effective_on !== null) {
                $entitlements->creditNewHire($request->user()->id, (int) $confirmation->id);
            } elseif ($today->format('m-d') === '01-01') {
                $entitlements->creditConfirmedEntitlementOnJanuaryFirst($request->user()->id, (int) $confirmation->id);
            } else {
                throw new DomainException('Gunakan pemulihan tutup tahun atau pengesahan prorata berstruktur.');
            }
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['credit' => $exception->getMessage()]);
        }

        return back();
    }

    public function confirm(Request $request, int $employee, AnnualEntitlementCreditService $entitlements, AnnualEntitlementCalculator $calculator): RedirectResponse
    {
        $currentYear = (int) now('Asia/Kuala_Lumpur')->format('Y');
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:'.$currentYear, 'max:'.($currentYear + 1)],
            'units' => ['required', 'integer', 'min:1'],
            'annual_units' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'eligibility_effective_on' => ['nullable', 'date_format:Y-m-d'],
            'reference' => ['required', 'string', 'max:120'],
            'key' => ['required', 'uuid'],
        ]);
        $actor = $request->user()->id;
        $year = (int) $data['year'];
        try {
            DB::transaction(function () use ($employee, $year, $data, $actor, $entitlements, $calculator): void {
                $record = DB::table('employees')->where('id', $employee)->lockForUpdate()->first(['id', 'service_start', 'service_end']);
                abort_if($record === null, 404);
                if (isset($data['annual_units'])) {
                    $preview = $calculator->calculate($record->service_start, $record->service_end, $year, (int) $data['annual_units']);
                    if (! $preview['can_use_for_confirmation'] || $preview['prorated_half_day_units'] !== (int) $data['units']) {
                        throw new DomainException('Pratonton tidak lagi sepadan atau memerlukan semakan HR. Kira semula sebelum pengesahan.');
                    }
                }
                $isNewHire = $record->service_start > sprintf('%04d-01-01', $year) && substr($record->service_start, 0, 4) === (string) $year;
                if ($isNewHire && (! isset($data['eligibility_effective_on'], $data['annual_units']))) {
                    throw new DomainException('Kelayakan pekerja baharu memerlukan pratonton prorata dan tarikh kuat kuasa yang disahkan HR.');
                }
                if (! $isNewHire && isset($data['eligibility_effective_on'])) {
                    throw new DomainException('Tarikh kelayakan ini hanya untuk pekerja baharu pertengahan tahun.');
                }
                $accounts = DB::table('leave_annual_accounts');
                $annualId = (clone $accounts)->where('employee_id', $employee)->where('leave_year', $year)->value('id')
                    ?? $accounts->insertGetId(['employee_id' => $employee, 'leave_year' => $year]);
                $tabung = DB::table('leave_tabung_accounts');
                if (! (clone $tabung)->where('employee_id', $employee)->exists()) {
                    $tabung->insert(['employee_id' => $employee]);
                }

                $entitlements->confirmAnnualEntitlement($actor, $annualId, (int) $data['units'], $data['reference'], $data['key'],
                    $data['eligibility_effective_on'] ?? null, $isNewHire ? (int) $data['annual_units'] : null);
            }, 3);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['units' => $exception->getMessage()]);
        }

        return back();
    }
}
