<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/** Bounded supersession: only where no active leave reconciliation is needed. */
class CalendarAmendmentActivation
{
    public function assess(stdClass $draft, stdClass $base, int $guardCount, bool $changed): array
    {
        $reason = null;
        $pending = app(CalendarPendingReconciliation::class)->plan($draft, $changed);
        if ($changed && $pending['reason'] !== null) {
            $reason = $pending['reason'];
        } elseif (! $changed && $guardCount > 0) {
            $reason = 'Rekod aktif atau sejarah yang tidak dapat disahkan wujud dalam tempoh pindaan. Rekonsiliasi diperlukan sebelum pengaktifan.';
        }
        $active = DB::table('leave_requests as request')
            ->leftJoin('leave_request_revisions as revision', fn ($join) => $join->on('revision.request_id', '=', 'request.id')->on('revision.revision', '=', 'request.current_revision'))
            ->leftJoin('leave_request_range_intents as intent', 'intent.revision_id', '=', 'revision.id')
            ->whereNotIn('request.status', ['REJECTED', 'CANCELLED']);
        if (! $changed && (clone $active)->whereNotNull('intent.revision_id')->where('intent.starts_on', '<=', $draft->effective_to)
            ->where('intent.ends_on', '>=', $draft->effective_from)->exists()) {
            $reason = 'Permohonan aktif mempunyai julat asal dalam tempoh pindaan. Rekonsiliasi diperlukan.';
        }
        // Legacy requests can omit holiday boundaries. On changed holiday dates,
        // conservatively block unknown original intent rather than assume no impact.
        if ($changed && (clone $active)->whereNull('intent.revision_id')->exists()) {
            $reason = 'Terdapat permohonan bukan terminal tanpa julat asal yang dapat disahkan. Impak tidak boleh dipastikan; rujuk HR.';
        }
        if (DB::table('leave_calendar_supersessions')->where('source_version_id', $base->id)->exists()) {
            $reason = 'Versi asal telah diganti. Cipta pindaan daripada versi yang masih aktif.';
        }
        $lineage = DB::table('leave_calendar_amendment_lineage')->where('draft_version_id', $draft->id)->first();
        if ($lineage === null && ! $this->hasLegacyCloneEvidence((int) $draft->id, (int) $base->id)) {
            $reason = 'Tiada pautan pindaan yang disahkan. Cipta draf pindaan daripada versi asal.';
        }
        if ($lineage !== null && (int) $lineage->source_version_id !== (int) $base->id) {
            $reason = 'Pautan versi asal tidak sepadan.';
        }

        return ['activation_reason' => $reason, 'preview_token' => $reason === null ? $this->fingerprint($draft, $base, $pending['plans']) : null,
            'pending_reconciliation_count' => count(array_filter($pending['plans'], fn ($plan) => $plan['old'] !== $plan['new']))];
    }

    public function activate(int $draftId, int $actorId, string $token, string $reference): void
    {
        abort_unless(app()->environment(['local', 'testing']), 403);
        if ($reference === '' || strlen($reference) > 100) {
            throw ValidationException::withMessages(['reference' => 'Rujukan pengesahan diperlukan (maksimum 100 bait).']);
        }
        DB::transaction(function () use ($draftId, $actorId, $token, $reference): void {
            abort_if(DB::table('leave_calendar_confirmation_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            abort_if(DB::table('leave_working_schedule_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            abort_if(DB::table('office_assignment_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $draft = DB::table('leave_calendar_versions')->where('id', $draftId)->lockForUpdate()->first();
            abort_if($draft === null, 404);
            // Replays of exactly the same confirmed action are safe; changed payloads are rejected.
            $existing = DB::table('leave_calendar_supersessions')->where('replacement_version_id', $draftId)->first();
            if ($existing !== null) {
                if ((int) $existing->activated_by === $actorId && $existing->reference === $reference && hash_equals($existing->preview_token, $token)) {
                    return;
                }
                throw ValidationException::withMessages(['preview_token' => 'Pindaan ini telah diaktifkan.']);
            }
            $preview = app(CalendarImpactPreview::class)->forDraft($draftId, 1);
            if ($preview['reason'] !== null || $preview['activation_reason'] !== null || $preview['preview_token'] === null
                || ! hash_equals($preview['preview_token'], $token)) {
                throw ValidationException::withMessages(['preview_token' => $preview['reason'] ?? $preview['activation_reason'] ?? 'Pratonton berubah. Muat semula dan sahkan sekali lagi.']);
            }
            $pending = app(CalendarPendingReconciliation::class)->plan($draft, $preview['added'] !== [] || $preview['removed'] !== []);
            if ($pending['reason'] !== null) {
                throw ValidationException::withMessages(['preview_token' => $pending['reason']]);
            }
            $baseId = (int) $preview['baseline']['id'];
            $base = DB::table('leave_calendar_versions')->where('id', $baseId)->lockForUpdate()->first();
            abort_if($base === null, 409);
            if (! DB::table('leave_calendar_amendment_lineage')->where('draft_version_id', $draftId)->exists()) {
                if (! $this->hasLegacyCloneEvidence($draftId, $baseId)) {
                    throw ValidationException::withMessages(['preview_token' => 'Bukti salinan versi asal tidak tersedia.']);
                }
                DB::table('leave_calendar_amendment_lineage')->insert([
                    'draft_version_id' => $draftId, 'source_version_id' => $baseId,
                    'created_by' => $actorId, 'created_at' => now(),
                ]);
            }
            DB::table('leave_calendar_versions')->where('id', $draftId)->update([
                'confirmed_by' => $actorId, 'confirmed_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('leave_calendar_supersessions')->insert([
                'source_version_id' => $baseId, 'replacement_version_id' => $draftId, 'activated_by' => $actorId,
                'reference' => $reference, 'preview_token' => $token, 'created_at' => now(),
            ]);
            // The ordinary lookup must now resolve the replacement uniquely.
            $lookup = app(ConfirmedVersionLookup::class);
            if ((int) $lookup->calendarFor($draft->effective_from)['version']->id !== $draftId
                || (int) $lookup->calendarFor($draft->effective_to)['version']->id !== $draftId) {
                throw ValidationException::withMessages(['preview_token' => 'Kalendar baharu tidak dapat disahkan secara unik.']);
            }
            app(CalendarPendingReconciliation::class)->apply($draftId, $actorId, $pending['plans']);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $actorId, 'action_code' => 'leave.calendar.amendment_activated',
                'target_ref' => 'calendar_version:'.$draftId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'calendar_draft_ui', 'correlation_id' => 'calendar_version:'.$baseId,
                    'changed_fields' => ['calendar_version', 'calendar_supersession']],
            ]);
        }, 3);
    }

    private function hasLegacyCloneEvidence(int $draftId, int $baseId): bool
    {
        return DB::table('audit_events')->where('action_code', 'leave.calendar.amendment_drafted')
            ->where('target_ref', 'calendar_version:'.$draftId)->where('outcome', 'SUCCESS')
            ->where('metadata->correlation_id', 'calendar_version:'.$baseId)->exists();
    }

    private function fingerprint(stdClass $draft, stdClass $base, array $plans): string
    {
        $days = DB::table('leave_calendar_days')->whereIn('calendar_version_id', [$draft->id, $base->id])
            ->orderBy('id')->get(['id', 'calendar_version_id', 'date', 'name', 'kind', 'original_day_id', 'cancelled_at', 'cancelled_by']);
        return hash('sha256', json_encode([$draft, $base, $days, $plans], JSON_THROW_ON_ERROR));
    }
}
