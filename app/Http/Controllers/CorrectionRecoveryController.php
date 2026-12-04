<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\Leave\CorrectionExpiryService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CorrectionRecoveryController extends Controller
{
    public function activate(Request $request, int $policy): RedirectResponse
    {
        $data = $request->validate(['acknowledged' => ['accepted'], 'reference' => ['required', 'string', 'max:120']]);
        $reference = trim($data['reference']);
        if ($reference === '' || strlen($reference) > 120) {
            throw ValidationException::withMessages(['reference' => 'Rujukan pengesahan HR diperlukan (maksimum 120 bait).']);
        }
        DB::transaction(function () use ($request, $policy, $reference): void {
            abort_if(DB::table('leave_working_schedule_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $p = DB::table('leave_correction_policies')->where('id', $policy)->lockForUpdate()->first();
            abort_if($p === null, 404);
            if ($p->activated_at !== null) return;
            if ($p->effective_from < now('Asia/Kuala_Lumpur')->toDateString()
                || (int) DB::table('leave_correction_policies')->orderByDesc('effective_from')->value('id') !== $policy) {
                throw ValidationException::withMessages(['reference' => 'Aktifkan versi terkini dengan tarikh kuat kuasa hari ini atau akan datang.']);
            }
            DB::table('leave_correction_policies')->where('id', $policy)->update([
                'activated_by' => $request->user()->id, 'activated_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s'),
                'activation_reference' => $reference,
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->id,
                'action_code' => 'leave.correction.policy_activated', 'target_ref' => 'correction_policy:'.$policy,
                'outcome' => 'SUCCESS', 'metadata' => ['source' => 'correction_policy_ui', 'changed_fields' => ['activated_at', 'activation_reference']],
            ]);
        }, 3);
        return back()->with('success', 'Polisi diaktifkan untuk pemulangan baharu dalam persekitaran pembangunan sahaja.');
    }

    public function index(Request $request): Response
    {
        $actor = $request->user();
        $rows = DB::table('leave_correction_deadlines as d')
            ->join('leave_request_revisions as revision', 'revision.id', '=', 'd.revision_id')
            ->join('leave_requests as r', 'r.id', '=', 'revision.request_id')
            ->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('r.requester_user_id', '<>', $actor->id)
            ->where(fn ($query) => $query->whereNull('e.user_id')->orWhere('e.user_id', '<>', $actor->id))
            ->selectSub(DB::table('leave_request_days')->whereColumn('revision_id', 'revision.id')->selectRaw('MIN(leave_date)'), 'starts_on')
            ->selectSub(DB::table('leave_request_days')->whereColumn('revision_id', 'revision.id')->selectRaw('MAX(leave_date)'), 'ends_on')
            ->addSelect(['d.id', 'd.enforced', 'd.proposed_due_at', 'd.proposed_reminder_on', 'd.review_opened_at',
                'd.review_reason', 'd.finding', 'd.finding_evidence', 'd.reviewed_at', 'd.reviewed_by', 'd.closed_at',
                'd.recovered_by', 'd.resubmitted_at', 'r.status', 'r.request_key', 'e.display_name'])
            ->orderByDesc('d.id')
            ->paginate(15, ['*'], 'page');
        return Inertia::render('leave/CorrectionRecovery', [
            'rows' => $rows, 'now' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s'),
            'access' => AnnualLeaveWorkflowController::capabilities($actor),
        ]);
    }

    public function recover(Request $request, int $deadline, CorrectionExpiryService $expiry): RedirectResponse
    {
        $data = $request->validate(['finding' => ['nullable', 'in:USED,NOT_USED'], 'evidence' => ['nullable', 'required_with:finding', 'string', 'max:2000']]);
        try {
            $result = $expiry->process($deadline, $request->user(), $data['finding'] ?? null, $data['evidence'] ?? null);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['recovery' => $exception->getMessage()]);
        }
        if ($result === 'NOT_FOUND') abort(404);
        $messages = [
            'CLOSED' => 'Penutupan sistem direkodkan sekali sahaja.',
            'HR_REVIEW' => 'Kes dikekalkan untuk semakan penggunaan sebenar.',
            'REMINDER_RECORDED' => 'Peringatan tersedia dalam peti masuk staf.',
            'NOT_DUE' => 'Tempoh belum tamat.',
            'INACTIVE' => 'Versi permohonan ini tidak lagi aktif.',
            'POLICY_PENDING' => 'Polisi atau kalendar belum sedia.',
            'RESERVATION_REVIEW' => 'Semak integriti tempahan dahulu.',
        ];
        return back()->with('success', $messages[$result] ?? $result);
    }

    public function notices(Request $request): Response
    {
        $actor = $request->user()->id;
        $columns = ['id', 'event', 'request_reference', 'message', 'created_at', 'read_at'];
        $correction = DB::table('leave_correction_notices')->where('recipient_id', $actor)
            ->select($columns)->selectRaw("'correction' AS notice_source");
        $calendar = DB::table('leave_calendar_notices')->where('recipient_id', $actor)
            ->select($columns)->selectRaw("'calendar' AS notice_source");
        $pending = DB::table('leave_pending_reminder_notices')->where('recipient_id', $actor)
            ->select($columns)->selectRaw("'pending' AS notice_source");
        $transfer = DB::table('leave_unit_transfer_notices')->where('recipient_id', $actor)
            ->select($columns)->selectRaw("'transfer' AS notice_source");
        $approved=DB::table('leave_calendar_approved_notices')->where('recipient_id',$actor)->select($columns)->selectRaw("'calendar-approved' AS notice_source");
        $review = DB::table('leave_calendar_review_notices')->where('recipient_id', $actor)
            ->select($columns)->selectRaw("'calendar-review' AS notice_source");
        $union = $correction->unionAll($calendar)->unionAll($pending)->unionAll($transfer)->unionAll($approved)->unionAll($review);
        if (\Illuminate\Support\Facades\Schema::hasTable('leave_el_evidence_notices')) {
            $union->unionAll(DB::table('leave_el_evidence_notices')->where('recipient_id', $actor)
                ->select($columns)->selectRaw("'el-evidence' AS notice_source"));
        }
        return Inertia::render('leave/CorrectionNotices', [
            'notices' => DB::query()->fromSub($union, 'notices')
                ->orderByDesc('created_at')->orderBy('notice_source')->orderByDesc('id')->paginate(15),
        ]);
    }

    public function readElEvidence(Request $request, int $notice): RedirectResponse
    {
        app(\App\Services\Leave\ElEvidenceService::class)->assertLocal();
        abort_unless($request->user()->status === 'ACTIVE', 403);
        DB::table('leave_el_evidence_notices')->where('recipient_id', $request->user()->id)
            ->where('id', $notice)->whereNull('read_at')->update(['read_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
        return back();
    }

    public function readTransfer(Request $request, int $notice): RedirectResponse
    {
        DB::table('leave_unit_transfer_notices')->where('recipient_id', $request->user()->id)
            ->where('id', $notice)->whereNull('read_at')->update(['read_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
        return back();
    }

    public function readPending(Request $request, int $notice): RedirectResponse
    {
        DB::table('leave_pending_reminder_notices')->where('recipient_id', $request->user()->id)
            ->where('id', $notice)->whereNull('read_at')->update(['read_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
        return back();
    }

    public function readCalendarReview(Request $request, int $notice): RedirectResponse
    {
        DB::table('leave_calendar_review_notices')->where('recipient_id', $request->user()->id)
            ->where('id', $notice)->whereNull('read_at')->update(['read_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
        return back();
    }

    public function readCalendarApproved(Request $request,int $notice): RedirectResponse
    {
        DB::table('leave_calendar_approved_notices')->where('recipient_id',$request->user()->id)->where('id',$notice)->whereNull('read_at')->update(['read_at'=>now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
        return back();
    }

    public function readCalendar(Request $request, int $notice): RedirectResponse
    {
        DB::table('leave_calendar_notices')->where('recipient_id', $request->user()->id)
            ->where('id', $notice)->whereNull('read_at')->update(['read_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
        return back();
    }

    public function read(Request $request, int $notice): RedirectResponse
    {
        DB::table('leave_correction_notices')->where('recipient_id', $request->user()->id)
            ->where('id', $notice)->whereNull('read_at')->update(['read_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s')]);
        return back();
    }
}
