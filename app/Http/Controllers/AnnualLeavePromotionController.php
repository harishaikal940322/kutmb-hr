<?php

namespace App\Http\Controllers;

use App\Services\Leave\PromotionCaseService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AnnualLeavePromotionController extends Controller
{
    private const CASE_STATUS = "CASE
        WHEN adjustment.ledger_entry_id IS NOT NULL AND adjustment.status = 'APPROVED' THEN 'posted'
        WHEN adjustment.status = 'REJECTED' THEN 'rejected'
        WHEN adjustment.status = 'PENDING' THEN 'decision'
        WHEN promotion.cap_confirmation_id IS NOT NULL THEN 'prepare'
        WHEN promotion.calculated_at IS NOT NULL THEN 'cap'
        WHEN promotion.validated_at IS NOT NULL THEN 'calculate'
        ELSE 'draft'
    END";

    public function index(Request $request): Response
    {
        $access = $this->access($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['draft', 'calculate', 'cap', 'prepare', 'decision', 'posted', 'rejected'])],
            'year' => ['nullable', 'integer', 'min:2000', 'max:9999'],
        ]);
        $q = $filters['q'] ?? '';
        $cases = DB::table('leave_promotion_cases as promotion')
            ->join('employees as employee', 'employee.id', '=', 'promotion.employee_id')
            ->leftJoin('leave_balance_adjustments as adjustment', 'adjustment.id', '=', 'promotion.adjustment_id')
            ->when($q !== '', fn ($query) => $query->where(function ($query) use ($q): void {
                $query->where('employee.display_name', 'like', '%'.$q.'%')->orWhere('employee.employee_no', 'like', '%'.$q.'%');
                if (preg_match('/^KP-0*([0-9]{1,16})$/iD', $q, $matches)) {
                    $query->orWhere('promotion.id', $matches[1]);
                }
            }))
            ->when($filters['year'] ?? null, fn ($query, $year) => $query->whereYear('promotion.effective_on', $year))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->whereRaw('('.self::CASE_STATUS.') = ?', [$status]))
            ->orderByDesc('promotion.id')->paginate(20, [
                'promotion.id', 'promotion.effective_on', 'employee.display_name', 'employee.employee_no',
                DB::raw(self::CASE_STATUS.' as status'),
            ])->withQueryString();

        return Inertia::render('leave/Promotions', [
            'access' => $access, 'cases' => $cases, 'filters' => $filters,
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
            'canRecord' => $request->user()->can(PromotionCaseService::PERMISSIONS['record']),
            'canEmployment' => $request->user()->can('hr.employees.view') && $request->user()->can('hr.assignments.manage'),
        ]);
    }

    public function create(Request $request, PromotionCaseService $service): Response
    {
        $access = $this->access($request);
        abort_unless($request->user()->can(PromotionCaseService::PERMISSIONS['record']), 403);
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'employee' => ['nullable', 'integer', 'min:1']]);
        $q = $filters['q'] ?? '';
        $actor = $request->user()->id;
        $today = now('Asia/Kuala_Lumpur');
        $year = $today->year;
        $query = DB::table('employees')->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', '<>', $actor))
            ->where('service_start', '<=', "$year-12-31")
            ->where(fn ($query) => $query->whereNull('service_end')->orWhere('service_end', '>=', "$year-01-01"));
        $selected = isset($filters['employee']) ? (clone $query)->where('id', $filters['employee'])
            ->first(['id', 'employee_no', 'display_name', 'user_id']) : null;
        abort_if(isset($filters['employee']) && $selected === null, 404);
        $employees = $selected === null ? $query->when($q !== '', fn ($query) => $query->where(fn ($query) => $query
            ->where('display_name', 'like', '%'.$q.'%')->orWhere('employee_no', 'like', '%'.$q.'%')))
            ->orderBy('display_name')->orderBy('id')->paginate(20, ['id', 'display_name', 'employee_no'])->withQueryString() : null;
        $options = $selected === null ? [] : DB::table('employee_assignments')->where('employee_id', $selected->id)
            ->whereYear('effective_from', $year)->orderByDesc('effective_from')->pluck('effective_from')
            ->map(fn ($date) => $service->employment($selected, $date))->filter()->values();
        if ($selected !== null) {
            unset($selected->user_id);
        }

        return Inertia::render('leave/PromotionCreate', [
            'access' => $access, 'employees' => $employees, 'employee' => $selected,
            'options' => $options, 'q' => $q, 'year' => $year,
            'canEmployment' => $request->user()->can('hr.employees.view') && $request->user()->can('hr.assignments.manage'),
        ]);
    }

    public function store(Request $request, PromotionCaseService $service): RedirectResponse
    {
        $this->access($request);
        abort_unless($request->user()->can(PromotionCaseService::PERMISSIONS['record']), 403);
        $data = $request->validate(['employee' => ['required', 'integer', 'min:1'], 'effective_on' => ['required', 'date_format:Y-m-d']]);
        $id = $this->attempt(fn () => $service->record($request->user()->id, $data['employee'], $data['effective_on']));

        return to_route('leave.annual.promotions.show', $id);
    }

    public function show(Request $request, int $promotion, PromotionCaseService $service): Response
    {
        $access = $this->access($request);
        $case = DB::table('leave_promotion_cases')->where('id', $promotion)->first();
        abort_if($case === null, 404);
        $employee = DB::table('employees')->where('id', $case->employee_id)->first();
        $adjustment = $service->adjustment($case);
        $cap = $case->cap_confirmation_id === null ? null : DB::table('leave_tabung_cap_confirmations')->where('id', $case->cap_confirmation_id)->first();
        $posted = $adjustment?->ledger_entry_id === null ? null : DB::table('leave_ledger_entries')->where('id', $adjustment->ledger_entry_id)->first();
        $calculator = $case->calculated_at === null ? null : DB::table('audit_events')
            ->where('target_ref', 'leave_promotion_case:'.$case->id)->where('action_code', 'hr.leave.promotion_case.impact_calculated')
            ->latest('id')->value('actor_id');
        $names = DB::table('users')->whereIn('id', array_filter([
            $case->created_by, $case->validated_by, $calculator, $cap?->confirmed_by, $adjustment?->prepared_by, $adjustment?->decided_by,
        ]))->pluck('name', 'id');
        $availability = $service->availability($case, $employee, $request->user()->id, $adjustment);
        $actions = [];
        foreach ($availability as $step => $reason) {
            if ($request->user()->can(PromotionCaseService::PERMISSIONS[$step])) {
                $actions[$step] = ['enabled' => $reason === null, 'reason' => $reason];
            }
        }

        return Inertia::render('leave/PromotionCase', [
            'access' => $access, 'actions' => $actions,
            'case' => [
                'id' => $case->id, 'effective_on' => $case->effective_on,
                'employee' => ['display_name' => $employee->display_name, 'employee_no' => $employee->employee_no],
                'record' => ['actor' => $names[$case->created_by], 'at' => $case->created_at],
                'employment' => $case->employment === null ? $service->employment($employee, $case->effective_on)
                    : json_decode($case->employment, true, flags: JSON_THROW_ON_ERROR),
                'employment_reference' => DB::table('employee_promotion_cases')->where('employee_id', $case->employee_id)
                    ->where('effective_on', $case->effective_on)->whereNotNull('confirmed_at')->value('reference'),
                'validation' => $case->validated_at === null ? null : [
                    'actor' => $names[$case->validated_by], 'at' => $case->validated_at, 'reference' => $case->evidence_reference,
                ],
                'calculation' => $case->calculation === null ? null : [
                    'at' => $case->calculated_at, 'actor' => $names[$calculator] ?? null,
                ] + json_decode($case->calculation, true, flags: JSON_THROW_ON_ERROR),
                'balances' => $service->balances($case),
                'cap' => $cap === null ? null : [
                    'actor' => $names[$cap->confirmed_by], 'at' => $cap->created_at,
                    'units' => $cap->annual_rate_units, 'reference' => $cap->reference,
                ],
                'existingCap' => $case->calculated_at !== null && $cap === null && $service->hasExistingCap($case, $employee),
                'adjustment' => $adjustment === null ? null : [
                    'id' => $adjustment->id, 'actor' => $names[$adjustment->prepared_by], 'at' => $adjustment->created_at,
                    'units' => $adjustment->signed_units, 'before' => $adjustment->prepared_balance, 'pending' => $adjustment->prepared_pending,
                    'reference' => $adjustment->evidence_reference, 'reason' => $adjustment->reason, 'status' => $adjustment->status,
                    'decision' => $adjustment->decided_at === null ? null : [
                        'actor' => $names[$adjustment->decided_by], 'at' => $adjustment->decided_at, 'reason' => $adjustment->decision_reason,
                    ],
                    'posting' => $posted === null ? null : [
                        'at' => $posted->created_at, 'entry' => $posted->id, 'before' => $adjustment->before_units, 'after' => $adjustment->after_units,
                    ],
                ],
            ],
        ]);
    }

    public function advance(Request $request, int $promotion, string $step, PromotionCaseService $service): RedirectResponse
    {
        $this->access($request);
        abort_unless($request->user()->can(PromotionCaseService::PERMISSIONS[$step]), 403);
        $data = $request->validate(match ($step) {
            'validate' => ['reference' => ['required', 'string', 'max:120']],
            'cap' => [
                'document_reference' => ['nullable', 'string', 'max:40'],
                'confirmation_notes' => ['nullable', 'string', 'max:100'],
            ],
            'approve', 'reject' => ['reason' => ['required', 'string', 'max:500'], 'key' => ['required', 'uuid']],
            default => [],
        });
        if ($step === 'cap' && filled($data['confirmation_notes'] ?? null)) {
            $document = trim($data['document_reference'] ?? '');
            $data['reference'] = 'Kenaikan pangkat'.($document === '' ? '' : ' | Ruj: '.$document)
                .' | Catatan: '.trim($data['confirmation_notes']);
            if (strlen($data['reference']) > 120) {
                throw ValidationException::withMessages(['confirmation_notes' => 'Ringkaskan rujukan dan catatan kepada 120 bait.']);
            }
        }
        $this->attempt(fn () => $service->advance($request->user()->id, $promotion, $step, $data));

        return to_route('leave.annual.promotions.show', $promotion)->with('success', 'Tindakan kes telah direkodkan.');
    }

    private function access(Request $request): array
    {
        abort_unless(PromotionCaseService::canView($request->user()), 403);

        return AnnualLeaveWorkflowController::capabilities($request->user());
    }

    private function attempt(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['workflow' => $exception->getMessage()]);
        }
    }
}
