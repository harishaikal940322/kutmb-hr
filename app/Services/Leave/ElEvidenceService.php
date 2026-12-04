<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class ElEvidenceService
{
    public const PENDING = ['WAITING_UNIT_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_FINAL', 'WAITING_SECRETARY_FINAL'];

    public function assertLocal(): void
    {
        abort_unless(app()->environment(['local', 'testing']) && DB::getDatabaseName() === 'kutmb_hr_dev', 403);
    }

    public function initial(array $result, int $actor, ?UploadedFile $file): void
    {
        if ($file === null && ! $result['replayed']) return;
        $this->assertLocal();
        if (DB::transactionLevel() < 1) throw new DomainException('EL evidence requires the submission transaction.');
        $id = (int) $result['request_id'];
        $revision = DB::table('leave_request_revisions as rev')->join('leave_requests as r', 'r.id', '=', 'rev.request_id')
            ->where('r.id', $id)->where('r.leave_type', 'EL')->where('r.requester_user_id', $actor)->where('rev.revision', 1)->value('rev.id');
        if ($revision === null) throw new DomainException('Permohonan EL asal tidak dapat disahkan.');
        $stored = DB::table('leave_el_documents')->where('revision_id', $revision)->where('scope_key', 'initial')->value('content_sha256');
        if ($result['replayed']) {
            if ($stored !== ($file === null ? null : hash('sha256', $file->getContent()))) throw new DomainException('Kunci permohonan digunakan dengan lampiran berbeza.');
            return;
        }
        if ($file !== null) $this->store($id, (int) $revision, $actor, null, $file);
    }

    public function store(int $id, int $revision, int $actor, ?int $case, UploadedFile $file): void
    {
        $this->assertLocal();
        $bytes = $file->getContent();
        $mime = $file->getMimeType();
        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true) || strlen($bytes) < 1 || strlen($bytes) > 2097152) {
            throw new DomainException('Format atau saiz fail tidak disokong.');
        }
        $document = DB::table('leave_el_documents')->insertGetId([
            'request_id' => $id, 'revision_id' => $revision, 'case_id' => $case, 'scope_key' => $case === null ? 'initial' : 'case:'.$case,
            'uploaded_by' => $actor, 'mime_type' => $mime, 'size_bytes' => strlen($bytes),
            'content_sha256' => hash('sha256', $bytes), 'encrypted_contents' => Crypt::encryptString(base64_encode($bytes)), 'created_at' => now(),
        ]);
        $this->audit($actor, $id, 'uploaded', 'el_document:'.$document);
    }

    public function hr(User $actor): bool
    {
        return $actor->can('leave.reports.view') && $actor->can('leave.attendance.review');
    }

    public function scope(User $actor, int $id): array
    {
        $this->assertLocal();
        abort_unless($actor->status === 'ACTIVE' && $actor->username !== null, 403);
        abort_if(DB::table('office_assignment_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
        $candidate = DB::table('leave_requests')->where('id', $id)->where('leave_type', 'EL')->first(['employee_id']);
        abort_if($candidate === null, 404);
        $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
        $r = DB::table('leave_requests')->where('id', $id)->lockForUpdate()->first();
        abort_if($r === null || $employee === null || (int) $employee->user_id !== (int) $r->requester_user_id, 404);
        $rev = DB::table('leave_request_revisions')->where('request_id', $id)->where('revision', $r->current_revision)->first();
        abort_if($rev === null, 404);
        $pending = in_array($r->status, self::PENDING, true);
        $own = (int) $actor->id === (int) $r->requester_user_id;
        if ($own && $actor->can('leave.request.self')) return [$r, $rev, $employee, 'staff'];
        if (! $own && $this->hr($actor) && ($pending || DB::table('leave_attendance_reviews')->where('revision_id', $rev->id)->exists())) return [$r, $rev, $employee, 'hr'];
        if (! $own && $pending && $actor->can('leave.request.decide')) {
            $step = DB::table('leave_effective_approval_steps')->where('revision_id', $rev->id)->where('step_order', $r->current_step_order)->first();
            if ($step !== null && (int) $step->assignee_user_id === (int) $actor->id
                && app(LeaveWorkflowTransitionPlanner::class)->statusForStage($step->stage_code) === $r->status
                && app(LeaveApprovalAssignmentResolver::class)->pendingRoleChangeReason((int) $r->requester_user_id, (int) $rev->id) === null) {
                $today = now('Asia/Kuala_Lumpur')->toDateString();
                $office = DB::table('approval_assignments')->where('id', $step->assignment_id)->first();
                if ($office !== null && (int) $office->user_id === (int) $actor->id && $office->office_code === $step->office_code
                    && ($office->unit_id === null ? null : (int) $office->unit_id) === ($step->unit_id === null ? null : (int) $step->unit_id)
                    && $office->effective_from <= $today && ($office->effective_to === null || $office->effective_to >= $today)) {
                    if ($step->stage_code !== 'UNIT_MANAGER_SUPPORT') return [$r, $rev, $employee, 'approver'];
                    $units = DB::table('employee_assignments')->where('employee_id', $employee->id)->where('effective_from', '<=', $today)
                        ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->get(['unit_id']);
                    if ($units->count() === 1 && $step->unit_id !== null && (int) $units->first()->unit_id === (int) $step->unit_id) return [$r, $rev, $employee, 'approver'];
                }
            }
        }
        abort(404);
    }

    /** Called under the same employee/request transaction as the evidence event. */
    public function notice(int $case, object $request, int $recipient, string $event): void
    {
        $this->assertLocal();
        if (DB::transactionLevel() < 1) throw new DomainException('Notifikasi memerlukan transaksi semakan EL.');
        $record = DB::table('leave_el_evidence_cases')->where('id', $case)->where('request_id', $request->id)->first();
        if ($record === null || $request->leave_type !== 'EL') throw new DomainException('Kes notifikasi EL tidak sepadan.');
        $message = match ($event) {
            'EL_EVIDENCE_REQUESTED' => 'HR meminta dokumen tambahan. Semak permohonan EL anda.',
            'EL_EVIDENCE_RECEIVED' => 'Dokumen tambahan telah diterima. Semak senarai dokumen EL.',
            'EL_EVIDENCE_CLOSED' => 'HR telah menutup semakan dokumen. Semak permohonan EL anda. Keputusan cuti tidak berubah melalui tindakan ini.',
            default => throw new DomainException('Jenis notifikasi EL tidak sah.'),
        };
        $expected = $event === 'EL_EVIDENCE_RECEIVED' ? (int) $record->requested_by : (int) $request->requester_user_id;
        if ($recipient !== $expected) throw new DomainException('Penerima notifikasi EL tidak sepadan.');
        if (DB::table('leave_el_evidence_notices')->where('case_id', $case)->where('recipient_id', $recipient)->where('event', $event)->exists()) return;
        DB::table('leave_el_evidence_notices')->insert([
            'case_id' => $case, 'recipient_id' => $recipient, 'event' => $event,
            'request_reference' => $request->request_key, 'message' => $message, 'created_at' => now(),
        ]);
    }

    public function audit(int $actor, int $request, string $action, string $ref): void
    {
        AuditEvent::query()->create(['occurred_at' => now(), 'actor_id' => $actor, 'action_code' => 'leave.el_evidence.'.$action,
            'target_ref' => 'leave_request:'.$request, 'outcome' => 'SUCCESS',
            'metadata' => ['source' => 'el_evidence_ui', 'correlation_id' => $ref]]);
    }
}
