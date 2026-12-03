<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\Leave\AnnualEntitlementRateResolver;
use App\Services\Leave\PromotionCaseService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmployeePromotionController extends Controller
{
    public function index(Request $request): Response
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $q = trim($data['q'] ?? '');
        $cases = DB::table('employee_promotion_cases as p')
            ->join('employees as e', 'e.id', '=', 'p.employee_id')
            ->join('employment_categories as c', 'c.id', '=', 'p.new_category_id')
            ->when($q !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('e.display_name', 'like', '%'.$q.'%')->orWhere('e.employee_no', 'like', '%'.$q.'%')))
            ->orderByDesc('p.id')->paginate(15, ['p.id', 'e.display_name', 'e.employee_no', 'p.effective_on',
                'p.new_position', 'c.name as new_category', 'p.confirmed_at', 'p.leave_state'])->withQueryString();

        return Inertia::render('employees/PromotionIndex', ['cases' => $cases, 'q' => $q, 'canViewExits' => $request->user()->can('leave.settlement.prepare') || $request->user()->can('leave.settlement.confirm')]);
    }

    public function create(Request $request): Response
    {
        $data = $request->validate(['employee' => ['nullable', 'integer', 'min:1'], 'q' => ['nullable', 'string', 'max:100']]);
        $q = trim($data['q'] ?? '');
        $query = DB::table('employees')->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', '<>', $request->user()->id));
        $employee = isset($data['employee']) ? (clone $query)->where('id', $data['employee'])->first(['id', 'display_name', 'employee_no', 'service_start', 'service_end']) : null;
        abort_if(isset($data['employee']) && $employee === null, 404);
        $employees = $employee === null ? $query->when($q !== '', fn ($query) => $query->where(fn ($query) => $query
            ->where('display_name', 'like', '%'.$q.'%')->orWhere('employee_no', 'like', '%'.$q.'%')))
            ->orderBy('display_name')->orderBy('id')->paginate(15, ['id', 'display_name', 'employee_no'])->withQueryString() : null;
        $assignment = $employee === null ? null : DB::table('employee_assignments as a')
            ->join('organization_units as u', 'u.id', '=', 'a.unit_id')
            ->join('employment_categories as c', 'c.id', '=', 'a.category_id')
            ->where('a.employee_id', $employee->id)->orderByDesc('a.effective_from')
            ->first(['a.id', 'a.category_id', 'a.effective_from', 'a.effective_to', 'u.name as unit', 'c.name as category']);
        // General job titles are documented in this case, not treated as approval-office assignments.
        $lastTitle = $assignment === null ? null : DB::table('employee_promotion_cases')
            ->where('assignment_id', $assignment->id)->whereNotNull('confirmed_at')->value('new_position');

        return Inertia::render('employees/PromotionCreate', [
            'employee' => $employee, 'employees' => $employees, 'assignment' => $assignment, 'oldTitle' => $lastTitle,
            'categories' => $employee === null ? [] : DB::table('employment_categories')->where('active', true)->orderBy('name')->get(['id', 'name']),
            'q' => $q, 'today' => now('Asia/Kuala_Lumpur')->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee' => ['required', 'integer', 'min:1'], 'old_assignment_id' => ['required', 'integer', 'min:1'],
            'new_category_id' => ['required', 'integer', 'min:1'], 'effective_on' => ['required', 'date_format:Y-m-d'],
            'old_position' => ['required', 'string', 'max:120'], 'new_position' => ['required', 'string', 'max:120'],
            'reference' => ['required', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        foreach (['old_position', 'new_position', 'reference'] as $field) {
            $data[$field] = trim($data[$field]);
            if ($data[$field] === '' || strlen($data[$field]) > 120) {
                throw ValidationException::withMessages([$field => 'Maklumat diperlukan dan maksimum 120 bait.']);
            }
        }
        $id = DB::transaction(function () use ($request, $data): int {
            $employee = $this->target($request, (int) $data['employee']);
            $existing = DB::table('employee_promotion_cases')->where('employee_id', $employee->id)
                ->where('effective_on', $data['effective_on'])->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->old_assignment_id === (int) $data['old_assignment_id']
                    && (int) $existing->new_category_id === (int) $data['new_category_id']
                    && $existing->old_position === $data['old_position'] && $existing->new_position === $data['new_position']
                    && $existing->reference === $data['reference'] && ($existing->notes ?? '') === trim($data['notes'] ?? '')) {
                    return (int) $existing->id;
                }
                throw ValidationException::withMessages(['effective_on' => 'Kes bagi pekerja dan tarikh ini sudah wujud. Semak senarai kes.']);
            }
            $this->validateTransition($employee, (int) $data['old_assignment_id'], (int) $data['new_category_id'], $data['effective_on']);
            $id = DB::table('employee_promotion_cases')->insertGetId([
                'employee_id' => $employee->id, 'old_assignment_id' => $data['old_assignment_id'],
                'new_category_id' => $data['new_category_id'], 'effective_on' => $data['effective_on'],
                'old_position' => $data['old_position'], 'new_position' => $data['new_position'],
                'reference' => $data['reference'], 'notes' => trim($data['notes'] ?? '') ?: null,
                'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            $this->audit($request, $id, 'recorded');

            return $id;
        }, 3);

        return to_route('employees.promotions.show', $id);
    }

    public function show(Request $request, int $promotion): Response
    {
        $case = DB::table('employee_promotion_cases as p')
            ->join('employees as e', 'e.id', '=', 'p.employee_id')
            ->join('employee_assignments as a', 'a.id', '=', 'p.old_assignment_id')
            ->join('organization_units as u', 'u.id', '=', 'a.unit_id')
            ->join('employment_categories as old', 'old.id', '=', 'a.category_id')
            ->join('employment_categories as new', 'new.id', '=', 'p.new_category_id')
            ->join('users as creator', 'creator.id', '=', 'p.created_by')
            ->leftJoin('users as confirmer', 'confirmer.id', '=', 'p.confirmed_by')
            ->where('p.id', $promotion)->first(['p.*', 'e.display_name', 'e.employee_no', 'e.user_id as target_user',
                'u.name as unit', 'old.name as old_category', 'new.name as new_category',
                'creator.name as creator', 'confirmer.name as confirmer']);
        abort_if($case === null, 404);
        $own = (int) $case->target_user === (int) $request->user()->id;
        $canLeave = PromotionCaseService::canView($request->user());
        $canLink = $canLeave && $request->user()->can(PromotionCaseService::PERMISSIONS['record']);
        $confirmReason = $own ? 'Tindakan pada rekod sendiri tidak dibenarkan.' : null;
        if ($case->confirmed_at === null && ! $own) {
            try {
                $employee = DB::table('employees')->where('id', $case->employee_id)->first();
                $this->validateTransition($employee, (int) $case->old_assignment_id, (int) $case->new_category_id, $case->effective_on, false);
            } catch (ValidationException $exception) {
                $confirmReason = collect($exception->errors())->flatten()->first();
            }
        }
        unset($case->target_user);
        if (! $canLeave) {
            $case->leave_case_id = null;
        }

        return Inertia::render('employees/PromotionDetail', ['case' => $case, 'confirmReason' => $confirmReason,
            'canLink' => ! $own && $canLink, 'canLeave' => $canLeave]);
    }

    public function confirm(Request $request, int $promotion, AnnualEntitlementRateResolver $rates, PromotionCaseService $leave): RedirectResponse
    {
        $request->validate(['acknowledged' => ['accepted']]);
        $candidate = DB::table('employee_promotion_cases')->where('id', $promotion)->first();
        abort_if($candidate === null, 404);
        DB::transaction(function () use ($request, $candidate, $rates, $leave): void {
            $employee = $this->target($request, (int) $candidate->employee_id);
            $case = DB::table('employee_promotion_cases')->where('id', $candidate->id)->lockForUpdate()->first();
            if ($case->confirmed_at !== null) {
                return;
            }
            [$old, $newCategory] = $this->validateTransition($employee, (int) $case->old_assignment_id, (int) $case->new_category_id, $case->effective_on);
            $now = now();
            DB::table('employee_assignments')->where('id', $old->id)->update([
                'effective_to' => CarbonImmutable::parse($case->effective_on)->subDay()->toDateString(), 'updated_at' => $now,
            ]);
            $assignmentId = DB::table('employee_assignments')->insertGetId([
                'employee_id' => $employee->id, 'unit_id' => $old->unit_id, 'category_id' => $case->new_category_id,
                'effective_from' => $case->effective_on, 'effective_to' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('employee_promotion_cases')->where('id', $case->id)->update([
                'assignment_id' => $assignmentId, 'confirmed_by' => $request->user()->id, 'confirmed_at' => $now,
            ]);
            $this->audit($request, $case->id, 'confirmed', ['assignment']);
            // Unresolved rates or leave permissions do not prevent recording an authorized employment change.
            $oldCode = DB::table('employment_categories')->where('id', $old->category_id)->value('code');
            $oldRate = $rates->resolve($employee->service_start, $employee->confirmation_date, $employee->service_end, $oldCode, substr($case->effective_on, 0, 4).'-01-01');
            $newRate = $rates->resolve($employee->service_start, $employee->confirmation_date, $employee->service_end, $newCategory->code, $case->effective_on);
            if ($oldRate['status'] === 'SUGGESTED' && $newRate['status'] === 'SUGGESTED'
                && $oldRate['annual_half_day_units'] === $newRate['annual_half_day_units']) {
                DB::table('employee_promotion_cases')->where('id', $case->id)->update(['leave_state' => 'NO_CHANGE']);
                $this->audit($request, $case->id, 'no_leave_change');

                return;
            }
            $this->tryLink($request, $case, $leave);
        }, 3);

        return to_route('employees.promotions.show', $promotion);
    }

    public function link(Request $request, int $promotion, PromotionCaseService $leave): RedirectResponse
    {
        abort_unless(PromotionCaseService::canView($request->user()) && $request->user()->can(PromotionCaseService::PERMISSIONS['record']), 403);
        $candidate = DB::table('employee_promotion_cases')->where('id', $promotion)->first();
        abort_if($candidate === null, 404);
        DB::transaction(function () use ($request, $candidate, $leave): void {
            $this->target($request, (int) $candidate->employee_id);
            $case = DB::table('employee_promotion_cases')->where('id', $candidate->id)->lockForUpdate()->first();
            if ($case->confirmed_at === null || $case->leave_state === 'NO_CHANGE') {
                throw ValidationException::withMessages(['workflow' => 'Kes ini belum disahkan atau tiada perubahan kadar cuti.']);
            }
            if ($case->leave_case_id === null && ! $this->tryLink($request, $case, $leave)) {
                throw ValidationException::withMessages(['workflow' => 'Kes cuti belum dapat dilink. Semak tarikh dan rekod pekerjaan.']);
            }
        }, 3);

        return to_route('employees.promotions.show', $promotion);
    }

    private function target(Request $request, int $employeeId): object
    {
        $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
        abort_if($employee === null, 404);
        abort_if((int) $employee->user_id === (int) $request->user()->id, 403);

        return $employee;
    }

    private function validateTransition(object $employee, int $oldId, int $newCategoryId, string $date, bool $lock = true): array
    {
        $year = now('Asia/Kuala_Lumpur')->format('Y');
        if (substr($date, 0, 4) !== $year || $date < $employee->service_start
            || ($employee->service_end !== null && $date > $employee->service_end)) {
            throw ValidationException::withMessages(['effective_on' => 'Pilih tarikh tahun semasa dalam tempoh perkhidmatan.']);
        }
        $query = DB::table('employee_assignments')->where('employee_id', $employee->id)->orderBy('effective_from');
        $assignments = ($lock ? $query->lockForUpdate() : $query)->get();
        $old = $assignments->last();
        if ($old === null || (int) $old->id !== $oldId || $old->effective_to !== null || $date <= $old->effective_from) {
            throw ValidationException::withMessages(['effective_on' => 'Penempatan asal tidak lagi sepadan atau tarikh bukan selepas penempatan terakhir.']);
        }
        foreach ($assignments as $assignment) {
            if ($assignment->id !== $old->id && ($assignment->effective_to === null || $assignment->effective_to >= $old->effective_from)) {
                throw ValidationException::withMessages(['effective_on' => 'Sejarah penempatan bertindih. Semakan HR diperlukan.']);
            }
        }
        $categoryQuery = DB::table('employment_categories')->where('id', $newCategoryId)->where('active', true);
        $category = ($lock ? $categoryQuery->lockForUpdate() : $categoryQuery)->first();
        $unitQuery = DB::table('organization_units')->where('id', $old->unit_id)->where('active', true);
        $unit = ($lock ? $unitQuery->lockForUpdate() : $unitQuery)->first();
        if ($category === null || $unit === null || (int) $old->category_id === $newCategoryId) {
            throw ValidationException::withMessages(['new_category_id' => 'Pilih kategori aktif yang berbeza; unit asal mesti aktif. Kes tanpa perubahan kategori belum disokong.']);
        }

        return [$old, $category];
    }

    private function tryLink(Request $request, object $case, PromotionCaseService $leave): bool
    {
        if (! PromotionCaseService::canView($request->user()) || ! $request->user()->can(PromotionCaseService::PERMISSIONS['record'])) {
            return false;
        }
        try {
            $id = $leave->record($request->user()->id, (int) $case->employee_id, $case->effective_on);
        } catch (DomainException) {
            return false;
        }
        DB::table('employee_promotion_cases')->where('id', $case->id)->update(['leave_case_id' => $id, 'leave_state' => 'LINKED']);
        $this->audit($request, $case->id, 'leave_linked', ['leave_case_id']);

        return true;
    }

    private function audit(Request $request, int $id, string $action, array $fields = []): void
    {
        AuditEvent::query()->create([
            'occurred_at' => now(), 'actor_id' => $request->user()->id,
            'action_code' => 'hr.employee.promotion.'.$action, 'target_ref' => 'employee_promotion:'.$id,
            'outcome' => 'SUCCESS', 'metadata' => ['source' => 'employee_promotion', 'changed_fields' => $fields],
        ]);
    }
}
