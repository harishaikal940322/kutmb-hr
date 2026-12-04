<?php

namespace App\Http\Controllers;

use App\Services\Leave\ElEvidenceService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ElEvidenceController extends Controller
{
    public function index(Request $request, ElEvidenceService $service): Response
    {
        $service->assertLocal();
        abort_unless($request->user()->status === 'ACTIVE' && $service->hr($request->user()), 403);
        $rows = DB::table('leave_requests as r')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->join('leave_request_revisions as rev', fn ($j) => $j->on('rev.request_id', '=', 'r.id')->on('rev.revision', '=', 'r.current_revision'))
            ->where('r.leave_type', 'EL')->whereColumn('e.user_id', 'r.requester_user_id')->where('r.requester_user_id', '<>', $request->user()->id)
            ->where(fn ($q) => $q->whereIn('r.status', ElEvidenceService::PENDING)->orWhereExists(fn ($s) => $s->from('leave_attendance_reviews as review')->whereColumn('review.revision_id', 'rev.id')))
            ->select(['r.id', 'r.request_key', 'r.status', 'e.display_name', 'rev.requested_units'])
            ->selectSub(DB::table('leave_el_documents')->whereColumn('request_id', 'r.id')->selectRaw('COUNT(*)'), 'documents')
            ->orderByDesc('r.id')->paginate(15);
        return Inertia::render('leave/ElEvidence', ['access' => AnnualLeaveWorkflowController::capabilities($request->user()),
            'rows' => $rows, 'detail' => null, 'documents' => [], 'cases' => [], 'absence_review' => null, 'rejection_funding' => null, 'role' => 'hr']);
    }

    public function show(Request $request, int $leaveRequest, ElEvidenceService $service): Response
    {
        $data = DB::transaction(function () use ($request, $leaveRequest, $service): array {
            [$r, $rev, $employee, $role] = $service->scope($request->user(), $leaveRequest);
            $service->audit((int) $request->user()->id, $leaveRequest, 'viewed', 'revision:'.$rev->id);
            return ['detail' => ['id' => $r->id, 'request_key' => $r->request_key, 'status' => $r->status,
                'display_name' => $employee->display_name, 'reason' => $rev->reason, 'requested_units' => $rev->requested_units,
                'pending' => in_array($r->status, ElEvidenceService::PENDING, true)],
                'documents' => DB::table('leave_el_documents')->where('request_id', $leaveRequest)->orderBy('id')->get(['id', 'case_id', 'mime_type', 'size_bytes', 'created_at']),
                'cases' => DB::table('leave_el_evidence_cases as c')->leftJoin('leave_el_evidence_closures as f', 'f.case_id', '=', 'c.id')
                    ->where('c.request_id', $leaveRequest)->orderByDesc('c.id')->get(['c.id', 'c.reason', 'c.created_at', 'f.note as closure_note', 'f.created_at as closed_at']),
                'absence_review' => $role === 'hr' ? app(\App\Services\Leave\ElSameDayAbsenceReview::class)->view($r, $rev) : null,
                'rejection_funding' => $role === 'hr' ? app(\App\Services\Leave\ElSameDayAbsenceReview::class)->funding($r, $rev) : null,
                'role' => $role];
        }, 3);
        return Inertia::render('leave/ElEvidence', [...$data, 'rows' => null, 'access' => AnnualLeaveWorkflowController::capabilities($request->user())]);
    }

    public function ask(Request $request, int $leaveRequest, ElEvidenceService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000'], 'key' => ['required', 'uuid']]);
        $reason = trim($data['reason']);
        if ($reason === '') throw ValidationException::withMessages(['reason' => 'Tujuan semakan diperlukan.']);
        DB::transaction(function () use ($request, $leaveRequest, $service, $data, $reason): void {
            [$r, $rev, , $role] = $service->scope($request->user(), $leaveRequest);
            abort_unless($role === 'hr', 403);
            $old = DB::table('leave_el_evidence_cases')->where('operation_key', $data['key'])->first();
            if ($old !== null) {
                abort_unless((int) $old->request_id === $leaveRequest && (int) $old->requested_by === (int) $request->user()->id && $old->reason === $reason, 409);
                return;
            }
            if (! in_array($r->status, ElEvidenceService::PENDING, true)) throw ValidationException::withMessages(['reason' => 'Permohonan tidak lagi pending.']);
            $id = DB::table('leave_el_evidence_cases')->insertGetId(['request_id' => $leaveRequest, 'revision_id' => $rev->id,
                'requested_by' => $request->user()->id, 'reason' => $reason, 'operation_key' => $data['key'], 'created_at' => now()]);
            $service->notice($id, $r, (int) $r->requester_user_id, 'EL_EVIDENCE_REQUESTED');
            $service->audit((int) $request->user()->id, $leaveRequest, 'additional_requested', 'el_case:'.$id);
        }, 3);
        return back()->with('success', 'Permintaan dokumen direkodkan.');
    }

    public function upload(Request $request, int $leaveRequest, int $case, ElEvidenceService $service): RedirectResponse
    {
        $request->validate(['attachment' => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:2048']]);
        try {
            DB::transaction(function () use ($request, $leaveRequest, $case, $service): void {
                [$r, , , $role] = $service->scope($request->user(), $leaveRequest);
                abort_unless($role === 'staff', 403);
                $record = DB::table('leave_el_evidence_cases')->where('id', $case)->where('request_id', $leaveRequest)->first();
                abort_if($record === null, 404);
                $file = $request->file('attachment');
                $old = DB::table('leave_el_documents')->where('case_id', $case)->value('content_sha256');
                if ($old !== null) {
                    if (! hash_equals($old, hash('sha256', $file->getContent()))) throw new DomainException('Dokumen untuk kes ini sudah diterima.');
                    return;
                }
                if (! in_array($r->status, ElEvidenceService::PENDING, true) || DB::table('leave_el_evidence_closures')->where('case_id', $case)->exists()) throw new DomainException('Permintaan dokumen tidak lagi terbuka.');
                $service->store($leaveRequest, (int) $record->revision_id, (int) $request->user()->id, $case, $file);
                $recipient = \App\Models\User::query()->find($record->requested_by);
                if ($recipient !== null && $recipient->status === 'ACTIVE' && $service->hr($recipient)) {
                    $service->notice($case, $r, (int) $recipient->id, 'EL_EVIDENCE_RECEIVED');
                }
            }, 3);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['attachment' => $e->getMessage()]);
        }
        return back()->with('success', 'Dokumen diterima.');
    }

    public function close(Request $request, int $leaveRequest, int $case, ElEvidenceService $service): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        $note = trim($data['note']);
        if ($note === '') throw ValidationException::withMessages(['note' => 'Catatan diperlukan.']);
        DB::transaction(function () use ($request, $leaveRequest, $case, $service, $note): void {
            [$r, , , $role] = $service->scope($request->user(), $leaveRequest);
            abort_unless($role === 'hr', 403);
            abort_unless(DB::table('leave_el_evidence_cases')->where('id', $case)->where('request_id', $leaveRequest)->exists(), 404);
            $old = DB::table('leave_el_evidence_closures')->where('case_id', $case)->first();
            if ($old !== null) {
                abort_unless((int) $old->closed_by === (int) $request->user()->id && $old->note === $note, 409);
                return;
            }
            DB::table('leave_el_evidence_closures')->insert(['case_id' => $case, 'closed_by' => $request->user()->id, 'note' => $note, 'created_at' => now()]);
            $service->notice($case, $r, (int) $r->requester_user_id, 'EL_EVIDENCE_CLOSED');
            $service->audit((int) $request->user()->id, $leaveRequest, 'case_closed', 'el_case:'.$case);
        }, 3);
        return back()->with('success', 'Semakan ditutup tanpa mengubah status cuti.');
    }

    public function recordAbsence(Request $request, int $leaveRequest, ElEvidenceService $service, \App\Services\Leave\ElSameDayAbsenceReview $review): RedirectResponse
    {
        $data = $request->validate([
            'revision_id' => ['required','integer','min:1'],
            'key' => ['required','uuid'],
            'evidence_reference' => ['required','string','max:255'],
            'findings' => ['required','array','min:1','max:732'],
            'findings.*.key' => ['required','string','distinct','max:13'],
            'findings.*.finding' => ['required','in:ABSENCE_CONFIRMED,NO_ABSENCE_CONFIRMED,UNCONFIRMED'],
        ]);
        try {
            DB::transaction(function () use ($request,$leaveRequest,$service,$review,$data): void {
                foreach (['leave_calendar_confirmation_guard','leave_working_schedule_guard'] as $guard) {
                    if (DB::table($guard)->where('id',1)->lockForUpdate()->first() === null) throw new DomainException('Guard kalendar tidak tersedia.');
                }
                [$r,$rev,,$role] = $service->scope($request->user(),$leaveRequest);
                abort_unless($role === 'hr',403);
                $review->record($r,$rev,(int)$request->user()->id,$data);
            },3);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['findings'=>$e->getMessage()]);
        }
        return back()->with('success','Dapatan penggunaan EL direkodkan. Keputusan akhir kekal pada pelulus berkuasa.');
    }

    public function download(Request $request, int $leaveRequest, int $document, ElEvidenceService $service): \Symfony\Component\HttpFoundation\Response
    {
        [$bytes, $mime] = DB::transaction(function () use ($request, $leaveRequest, $document, $service): array {
            $service->scope($request->user(), $leaveRequest);
            $row = DB::table('leave_el_documents')->where('id', $document)->where('request_id', $leaveRequest)->first();
            abort_if($row === null, 404);
            $bytes = base64_decode(Crypt::decryptString($row->encrypted_contents), true);
            abort_unless(is_string($bytes) && strlen($bytes) === (int) $row->size_bytes && hash_equals($row->content_sha256, hash('sha256', $bytes)), 409);
            $service->audit((int) $request->user()->id, $leaveRequest, 'downloaded', 'el_document:'.$document);
            return [$bytes, $row->mime_type];
        }, 3);
        $ext = match ($mime) { 'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', default => 'bin' };
        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="el-document-'.$document.'.'.$ext.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
