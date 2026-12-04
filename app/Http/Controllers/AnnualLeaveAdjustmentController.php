<?php

namespace App\Http\Controllers;

use App\Services\Leave\LeaveAdjustmentService;
use App\Services\Leave\PromotionCaseService;
use App\Services\Leave\PromotionEntitlementAdjustmentService;
use App\Services\Leave\LeaveAdjustmentBatchService;
use Illuminate\Http\JsonResponse;
use App\Services\Leave\LeaveRequestWorkflowService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AnnualLeaveAdjustmentController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user();
        $prepare = $actor->can('leave.adjustment.prepare');
        $decide = $actor->can('leave.adjustment.decide');
        abort_unless($prepare || $decide, 403);
        $rows = DB::table('leave_balance_adjustments as adjustment')
            ->join('employees as employee', 'employee.id', '=', 'adjustment.employee_id')
            ->join('users as maker', 'maker.id', '=', 'adjustment.prepared_by')
            ->leftJoin('leave_promotion_cases as promotion', 'promotion.adjustment_id', '=', 'adjustment.id')
            ->leftJoin('users as checker', 'checker.id', '=', 'adjustment.decided_by')
            ->leftJoin('leave_late_reconciliations as reconciliation', fn ($join) => $join->on('reconciliation.source_id', '=', 'adjustment.id')
                ->on('reconciliation.annual_account_id', '=', 'adjustment.annual_account_id')->where('reconciliation.source_kind', 'HR_ADJUSTMENT'))
            ->when(! $decide, fn ($query) => $query->where('adjustment.prepared_by', $actor->id))
            ->whereNull('adjustment.batch_id')->orderByDesc('adjustment.id')->paginate(25, [
                'adjustment.id', 'employee.display_name', 'employee.employee_no', 'adjustment.leave_year', 'adjustment.bucket',
                'adjustment.source_year', 'adjustment.signed_units', 'adjustment.reason', 'adjustment.evidence_reference',
                'adjustment.historical_eligible', 'reconciliation.transfer_units as reconciliation_transfer', 'reconciliation.burn_units as reconciliation_burn',
                'adjustment.prepared_balance', 'adjustment.prepared_pending', 'adjustment.status', 'adjustment.before_units',
                'adjustment.after_units', 'adjustment.decision_reason', 'adjustment.created_at', 'maker.name as prepared_by_name',
                'checker.name as decided_by_name', 'adjustment.prepared_by', 'employee.user_id as target_user_id',
                'promotion.id as promotion_case_id', 'adjustment.submission_key', 'adjustment.employee_id',
            ])->through(function ($row) use ($decide, $actor): array {
                $result = (array) $row;
                unset($result['prepared_by'], $result['target_user_id'], $result['submission_key'], $result['employee_id'], $result['promotion_case_id']);
                $promotion = $row->promotion_case_id !== null || ($row->status === 'PENDING' && PromotionEntitlementAdjustmentService::isCurrentPromotion($row));
                $result['promotion_url'] = $promotion && PromotionCaseService::canView($actor)
                    ? ($row->promotion_case_id === null ? route('leave.annual.promotions', ['q' => $row->employee_no], false)
                        : route('leave.annual.promotions.show', $row->promotion_case_id, false)) : null;
                $result['promotion_decision'] = $promotion && $decide && $row->status === 'PENDING';
                $result['can_decide'] = ! $promotion && $decide && $row->status === 'PENDING'
                    && (int) $row->prepared_by !== $actor->id && (int) $row->target_user_id !== $actor->id;

                return $result;
            });

        $batches = DB::table('leave_adjustment_batches as batch')
            ->join('users as maker', 'maker.id', '=', 'batch.prepared_by')
            ->leftJoin('users as checker', 'checker.id', '=', 'batch.decided_by')
            ->when(! $decide, fn ($query) => $query->where('batch.prepared_by', $actor->id))
            ->orderByDesc('batch.id')->paginate(10, ['batch.*', 'maker.name as prepared_by_name', 'checker.name as decided_by_name'], 'batch_page');
        $members = DB::table('leave_balance_adjustments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->whereIn('a.batch_id', $batches->getCollection()->pluck('id'))->orderBy('a.employee_id')
            ->get(['a.batch_id', 'e.employee_no', 'e.display_name', 'e.user_id', 'a.prepared_balance', 'a.prepared_pending', 'a.before_units', 'a.after_units'])->groupBy('batch_id');
        $batches->through(function ($batch) use ($members, $actor, $decide): array {
            $children = $members->get($batch->id, collect());
            $canDecide = $decide && $batch->status === 'PENDING' && (int) $batch->prepared_by !== $actor->id
                && $children->isNotEmpty() && ! $children->contains(fn ($child) => (int) $child->user_id === $actor->id);
            $result = (array) $batch;
            unset($result['submission_key'], $result['payload_hash'], $result['decision_key'], $result['prepared_by'], $result['decided_by']);
            $result['excluded'] = json_decode($batch->excluded, true, 512, JSON_THROW_ON_ERROR);
            $result['members'] = $children->map(function ($child): array {
                $row = (array) $child;
                unset($row['user_id'], $row['batch_id']);
                return $row;
            })->values();
            $result['can_decide'] = $canDecide;
            return $result;
        });

        return Inertia::render('leave/Adjustments', [
            'batches' => $batches,
            'access' => AnnualLeaveWorkflowController::capabilities($actor),
            'canPrepare' => $prepare, 'year' => (int) now('Asia/Kuala_Lumpur')->format('Y'), 'adjustments' => $rows,
            'specialCases' => DB::table('leave_request_partial_cancellations as p')
                ->join('leave_requests as q', 'q.id', '=', 'p.request_id')->join('employees as e', 'e.id', '=', 'q.employee_id')
                ->where('p.case_kind', 'AFTER_END')->when(! $decide, fn ($query) => $query->where('p.requested_by', $actor->id))
                ->where(fn ($query) => $query->whereNull('e.user_id')->orWhere('e.user_id', '<>', $actor->id))
                ->orderByDesc('p.id')->simplePaginate(20, ['p.id', 'q.request_key', 'e.employee_no', 'e.display_name', 'p.status',
                    'p.request_reason', 'p.evidence_reference', 'p.actual_return_date', 'p.actual_return_session', 'p.unused_half_day_units',
                    DB::raw('(SELECT SUM(recon.transfer_units) FROM leave_partial_refund_reconciliations AS recon WHERE recon.partial_cancellation_id = p.id) AS reconciliation_transfer'),
                    DB::raw('(SELECT SUM(recon.burn_units) FROM leave_partial_refund_reconciliations AS recon WHERE recon.partial_cancellation_id = p.id) AS reconciliation_burn')], 'special_page'),
            'specialCandidates' => $prepare ? DB::table('leave_requests as q')
                ->join('leave_request_revisions as r', fn ($join) => $join->on('r.request_id', '=', 'q.id')->on('r.revision', '=', 'q.current_revision'))
                ->join('leave_reservations as b', 'b.id', '=', 'r.reservation_id')->join('employees as e', 'e.id', '=', 'q.employee_id')
                ->where('q.status', 'APPROVED')->where('q.leave_type', 'AL')->where('b.status', 'COMMITTED')
                ->where('b.leave_year', '<=', (int) now('Asia/Kuala_Lumpur')->format('Y'))->whereColumn('e.user_id', 'q.requester_user_id')
                ->where('e.user_id', '<>', $actor->id)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('leave_request_days as d')->whereColumn('d.revision_id', 'r.id')->where('d.leave_date', '>', now('Asia/Kuala_Lumpur')->toDateString()))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('leave_annual_commitments as cm')->whereColumn('cm.reservation_id','b.id')->where('cm.status','COMMITTED'))
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('leave_active_slots as s')->whereColumn('s.reservation_id','b.id')->where('s.status','COMMITTED'))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('leave_request_partial_cancellations as p')->whereColumn('p.request_id', 'q.id')->whereIn('p.status', ['REQUESTED', 'HR_VERIFIED', 'CONFIRMED']))
                ->where(function ($query): void {
                    $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('leave_calendar_approved_refunds as c')->whereColumn('c.reservation_id', 'b.id'))
                        ->orWhere('b.leave_year', (int) now('Asia/Kuala_Lumpur')->format('Y'))
                        ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('leave_calendar_commitment_reductions as c')
                            ->whereColumn('c.reservation_id','b.id'));
                })
                ->orderByDesc('q.id')->limit(50)->get(['q.request_key', 'e.employee_no', 'e.display_name', 'b.leave_year']) : [],
            'employees' => $prepare ? DB::table('employees')->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '<>', $actor->id))
                ->orderBy('display_name')->get(['id', 'employee_no', 'display_name']) : [],
        ]);
    }

    public function store(Request $request, LeaveAdjustmentService $service): RedirectResponse
    {
        $data = $request->validate([
            'employee' => ['required', 'integer', 'min:1'], 'bucket' => ['required', 'in:AL,TABUNG'],
            'leave_year' => ['nullable', 'integer', 'min:1900', 'max:'.now('Asia/Kuala_Lumpur')->year],
            'historical_eligible' => ['nullable', 'boolean'],
            'source_year' => ['nullable', 'required_if:bucket,TABUNG', 'integer', 'min:1900', 'max:'.now('Asia/Kuala_Lumpur')->year],
            'units' => ['required', 'integer', 'min:-100000', 'max:100000', 'not_in:0'],
            'reason' => ['required', 'string', 'max:1000'], 'evidence_reference' => ['required', 'string', 'max:120'], 'key' => ['required', 'uuid'],
        ]);
        try {
            $service->prepare($request->user()->id, $data);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['units' => $exception->getMessage()]);
        }

        return back()->with('success', 'Pelarasan disediakan. Baki belum berubah.');
    }

    private function batchInput(Request $request, bool $submit): array
    {
        return $request->validate([
            'mode' => ['required', 'in:SELECTED,ALL'],
            'employees' => ['required_if:mode,SELECTED', 'array'], 'employees.*' => ['integer', 'min:1', 'distinct'],
            'leave_year' => ['required', 'integer', 'in:'.now('Asia/Kuala_Lumpur')->year],
            'bucket' => ['required', 'in:AL,TABUNG'],
            'source_year' => ['nullable', 'required_if:bucket,TABUNG', 'integer', 'min:1900', 'max:'.now('Asia/Kuala_Lumpur')->year],
            'units' => ['required', 'integer', 'min:-100000', 'max:100000', 'not_in:0'],
            'reason' => ['required', 'string', 'max:1000'], 'evidence_reference' => ['required', 'string', 'max:120'],
            ...($submit ? ['key' => ['required', 'uuid'], 'preview_token' => ['required', 'string', 'size:64']] : []),
        ]);
    }

    public function previewBatch(Request $request, LeaveAdjustmentBatchService $service): JsonResponse
    {
        $data = $this->batchInput($request, false);
        try {
            return response()->json($service->preview($request->user()->id, $data))->header('Cache-Control', 'no-store');
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['units' => $exception->getMessage()]);
        }
    }

    public function storeBatch(Request $request, LeaveAdjustmentBatchService $service): RedirectResponse
    {
        $data = $this->batchInput($request, true);
        try {
            $service->prepare($request->user()->id, $data);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['units' => $exception->getMessage()]);
        }
        return back()->with('success', 'Batch pelarasan disediakan. Baki belum berubah.');
    }

    public function decideBatch(Request $request, int $batch, LeaveAdjustmentBatchService $service): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:APPROVED,REJECTED'], 'reason' => ['required', 'string', 'max:1000'], 'key' => ['required', 'uuid']]);
        try {
            $service->decide($request->user()->id, $batch, $data);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['decision' => $exception->getMessage()]);
        }
        return back()->with('success', 'Keputusan batch direkodkan.');
    }

    public function prepareSpecial(Request $request, LeaveRequestWorkflowService $workflow): RedirectResponse
    {
        $data = $request->validate([
            'request_key' => ['required', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:1000'],
            'evidence_reference' => ['required', 'string', 'max:120'],
            'key' => ['required', 'uuid'],
        ]);
        $id = DB::table('leave_requests')->where('request_key', trim($data['request_key']))->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['request_key' => 'Permohonan asal tidak ditemui.']);
        }
        try {
            $workflow->prepareAfterEndCancellation($request->user()->id, (int) $id, $data['key'], $data['reason'], $data['evidence_reference']);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['request_key' => $exception->getMessage()]);
        }

        return back()->with('success', 'Pelarasan khas disediakan. Baki belum berubah.');
    }

    public function decide(Request $request, int $adjustment, LeaveAdjustmentService $service): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:APPROVED,REJECTED'], 'reason' => ['required', 'string', 'max:1000'], 'key' => ['required', 'uuid'], 'historical_verified' => ['nullable', 'boolean']]);
        try {
            $service->decide($request->user()->id, $adjustment, $data);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['decision' => $exception->getMessage()]);
        }

        return back()->with('success', 'Keputusan pelarasan direkodkan.');
    }
}
