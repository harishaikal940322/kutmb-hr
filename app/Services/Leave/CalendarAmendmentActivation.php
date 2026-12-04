<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/** Calendar supersession with bounded, atomic pending reconciliation. */
class CalendarAmendmentActivation
{
    public function assess(stdClass $draft, stdClass $base, array $changedDates): array
    {
        $pending = app(CalendarPendingReconciliation::class)->plan($draft, $changedDates);
        $reason = $pending['reason'];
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

        return ['activation_reason' => $reason, 'preview_token' => $reason === null ? $this->fingerprint($draft, $base, [$pending['plans'],$pending['approved_plans'],$pending['commitment_plans'],$pending['review_plans'],$pending['deadline_plans']]) : null,
            'pending_reconciliation_count' => count(array_filter($pending['plans'], fn ($plan) => $plan['old'] !== $plan['new'])),
            'pending_el_requirements' => array_merge([], ...array_column($pending['plans'], 'el_changes')),
            'pending_primary_year_changes' => count(array_filter($pending['plans'], fn ($plan) => $plan['old_primary_year'] !== $plan['primary_year'])),
            'deadline_reconciliation_count' => count($pending['deadline_plans']),
            'deadline_changes' => array_map(fn ($plan) => ['key' => $plan['request_key'], 'before' => $plan['old_due'], 'after' => $plan['new_due'],
                'reminder_before' => $plan['old_reminder'], 'reminder_after' => $plan['new_reminder']], $pending['deadline_plans']),
            'zero_cancel_count' => count(array_filter($pending['plans'], fn ($plan) => $plan['new'] === [])),
            'review_count' => count(array_filter($pending['review_plans'], fn ($plan) => $plan['kind'] !== 'DRAFT_RECALC')),
            'draft_recalculation_count' => count(array_filter($pending['review_plans'], fn ($plan) => $plan['kind'] === 'DRAFT_RECALC')),
            'review_cases' => array_map(fn ($plan) => ['key' => $plan['request_key'], 'kind' => $plan['kind'], 'reason' => $plan['reason']], $pending['review_plans']),
            'commitment_reduction_count' => count(array_filter($pending['commitment_plans'],fn($plan)=>$plan['reduced_units']>0)),
            'commitment_reduction_units' => array_sum(array_column($pending['commitment_plans'],'reduced_units')),
            'commitment_reductions' => array_map(fn ($plan) => ['key'=>$plan['request']['request_key'],'year'=>$plan['year'],
                'before'=>$plan['before_units'],'after'=>$plan['after_units'],'units'=>$plan['reduced_units'],'effective_before'=>$plan['effective_before'],'effective_after'=>$plan['effective_after']],
                array_values(array_filter($pending['commitment_plans'],fn($plan)=>$plan['reduced_units']>0))),
            'approved_refund_count'=>count($pending['approved_plans'])+count(array_filter($pending['commitment_plans'],fn($plan)=>$plan['posted_units']>0)),
            'approved_refund_units'=>array_sum(array_column($pending['approved_plans'],'annual_units'))+array_sum(array_column($pending['approved_plans'],'tabung_units'))+array_sum(array_column($pending['commitment_plans'],'posted_units')),
            'approved_burn_units'=>array_sum(array_column($pending['approved_plans'],'burn_units')),
            'approved_refunds'=>[...array_map(fn($plan)=>['key'=>$plan['request']['request_key'],'annual_units'=>$plan['annual_units'],'tabung_units'=>$plan['tabung_units'],'burn_units'=>$plan['burn_units'],'effective_before'=>$plan['effective_before'],'effective_after'=>$plan['effective_after']],$pending['approved_plans']),
                ...array_map(fn($plan)=>['key'=>$plan['request']['request_key'],'annual_units'=>$plan['posted_units'],'tabung_units'=>0,'burn_units'=>0,'effective_before'=>$plan['effective_before'],'effective_after'=>$plan['effective_after']],
                    array_values(array_filter($pending['commitment_plans'],fn($plan)=>$plan['posted_units']>0)))]];
    }

    public function activate(int $draftId, int $actorId, string $token, string $reference, array $elFindings = []): void
    {
        abort_unless(app()->environment(['local', 'testing']), 403);
        if ($reference === '' || strlen($reference) > 100) {
            throw ValidationException::withMessages(['reference' => 'Rujukan pengesahan diperlukan (maksimum 100 bait).']);
        }
        DB::transaction(function () use ($draftId, $actorId, $token, $reference, $elFindings): void {
            abort_if(DB::table('leave_calendar_confirmation_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            abort_if(DB::table('leave_working_schedule_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            abort_if(DB::table('office_assignment_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $draft = DB::table('leave_calendar_versions')->where('id', $draftId)->lockForUpdate()->first();
            abort_if($draft === null, 404);
            // Replays of exactly the same confirmed action are safe; changed payloads are rejected.
            $existing = DB::table('leave_calendar_supersessions')->where('replacement_version_id', $draftId)->first();
            if ($existing !== null) {
                if ((int) $existing->activated_by === $actorId && $existing->reference === $reference && hash_equals($existing->preview_token, $token)) {
                    app(CalendarPendingElEvidence::class)->assertReplay($draftId, $elFindings);
                    return;
                }
                throw ValidationException::withMessages(['preview_token' => 'Pindaan ini telah diaktifkan.']);
            }
            $preview = app(CalendarImpactPreview::class)->forDraft($draftId, 1);
            if ($preview['reason'] !== null || $preview['activation_reason'] !== null || $preview['preview_token'] === null
                || ! hash_equals($preview['preview_token'], $token)) {
                throw ValidationException::withMessages(['preview_token' => $preview['reason'] ?? $preview['activation_reason'] ?? 'Pratonton berubah. Muat semula dan sahkan sekali lagi.']);
            }
            $pending = app(CalendarPendingReconciliation::class)->plan($draft, [...$preview['added'], ...$preview['removed']]);
            if ($pending['reason'] !== null) {
                throw ValidationException::withMessages(['preview_token' => $pending['reason']]);
            }
            $elEvidence = app(CalendarPendingElEvidence::class)->prepare($pending['plans'], $elFindings);
            $baseId = (int) $preview['baseline']['id'];
            $base = DB::table('leave_calendar_versions')->where('id', $baseId)->lockForUpdate()->first();
            abort_if($base === null, 409);
            if (!hash_equals($token,$this->fingerprint($draft,$base,[$pending['plans'],$pending['approved_plans'],$pending['commitment_plans'],$pending['review_plans'],$pending['deadline_plans']]))) throw ValidationException::withMessages(['preview_token'=>'Sumber preview berubah. Refresh dan sahkan semula.']);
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
            app(CalendarApprovedReconciliation::class)->apply($draftId,$actorId,$pending['approved_plans']);
            app(CalendarCommitmentReconciliation::class)->apply($draft, $actorId, [...$preview['added'], ...$preview['removed']], $pending['commitment_plans']);
            app(CalendarPendingReconciliation::class)->apply($draftId, $actorId, $pending['plans'], $elEvidence);
            app(CalendarReviewReconciliation::class)->apply($draftId, $actorId, $pending['review_plans']);
            app(CalendarCorrectionDeadlineReconciliation::class)->apply($draft, $actorId, [...$preview['added'], ...$preview['removed']], $pending['deadline_plans']);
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
