<?php

namespace App\Services\Leave;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only CT-DEC-010 planning evidence; never a balance or activation authorization. */
class CalendarImpactPreview
{
    public function forDraft(int $versionId, int $page): array
    {
        abort_unless(app()->environment(['local', 'testing']), 403);
        abort_unless(Schema::hasTable('leave_calendar_usage_snapshots') && Schema::hasTable('leave_employee_history_markers'), 503);

        return DB::transaction(function () use ($versionId, $page): array {
            $draft = DB::table('leave_calendar_versions')->where('id', $versionId)->first();
            abort_if($draft === null, 404);
            $empty = ['baseline' => null, 'added' => [], 'removed' => [], 'rows' => [], 'total' => 0, 'page' => 1, 'guard_count' => 0, 'reason' => null,
                'activation_reason' => 'Pratonton sah diperlukan sebelum pengaktifan.', 'preview_token' => null];
            if ($draft->confirmed_at !== null || $draft->confirmed_by !== null || $draft->cancelled_at !== null
                || $draft->cancelled_by !== null || $draft->effective_to === null || $draft->effective_to < $draft->effective_from) {
                return [...$empty, 'reason' => 'Pilih draf aktif dengan tempoh mula dan tamat yang sah.'];
            }
            // One exact-period baseline only. Never silently infer missing calendar coverage.
            $baselines = DB::table('leave_calendar_versions')->where('id', '<>', $versionId)
                ->where('effective_from', '<=', $draft->effective_to)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $draft->effective_from))
                ->whereNotNull('confirmed_at')
                ->whereNotIn('id', DB::table('leave_calendar_supersessions')->select('source_version_id'))->get();
            if ($baselines->count() !== 1) {
                return [...$empty, 'reason' => 'Perbandingan pindaan memerlukan tepat satu kalendar asal disahkan. Versi baharu atau liputan bercampur tidak boleh dibandingkan dalam skop ini.'];
            }
            $base = $baselines->first();
            $lineage = DB::table('leave_calendar_amendment_lineage')->where('draft_version_id', $versionId)->first();
            if ($lineage !== null && (int) $lineage->source_version_id !== (int) $base->id) {
                return [...$empty, 'reason' => 'Versi asal dalam rekod pindaan tidak lagi sepadan. Semakan HR diperlukan.'];
            }
            if ($base->confirmed_by === null || $base->cancelled_at !== null || $base->cancelled_by !== null
                || $base->effective_from !== $draft->effective_from || $base->effective_to !== $draft->effective_to) {
                return [...$empty, 'reason' => 'Tempoh atau status kalendar asal tidak sepadan. Semakan HR diperlukan.'];
            }
            $dates = function ($version): ?array {
                $all = DB::table('leave_calendar_days')->where('calendar_version_id', $version->id)->get();
                if ($all->contains(fn ($day) => ($day->cancelled_at === null) !== ($day->cancelled_by === null))) {
                    return null;
                }
                $active = $all->whereNull('cancelled_at')->keyBy('id');
                foreach ($active as $day) {
                    $original = $active->get($day->original_day_id);
                    if ($day->date < $version->effective_from || $day->date > $version->effective_to
                        || ! in_array($day->kind, ['holiday', 'replacement'], true)
                        || ($day->kind === 'holiday' && $day->original_day_id !== null)
                        || ($day->kind === 'replacement' && ($original === null || $original->kind !== 'holiday' || $original->date === $day->date))) {
                        return null;
                    }
                }
                return $active->pluck('date')->unique()->sort()->values()->all();
            };
            $old = $dates($base);
            $new = $dates($draft);
            if ($old === null || $new === null) {
                return [...$empty, 'reason' => 'Data tarikh atau pautan cuti gantian tidak konsisten. Betulkan draf terlebih dahulu.'];
            }
            $added = array_values(array_diff($new, $old));
            $removed = array_values(array_diff($old, $new));
            $changed = [...$added, ...$removed];
            $guardCount = DB::table('leave_calendar_usage_snapshots as snapshot')
                ->join('leave_employee_history_markers as marker', 'marker.id', '=', 'snapshot.history_marker_id')
                ->leftJoin('leave_requests as request', 'request.request_key', '=', 'marker.request_key')
                ->whereIn('snapshot.leave_date', $changed)
                ->where(fn ($query) => $query->whereNull('request.id')->orWhereNotIn('request.status', ['REJECTED', 'CANCELLED']))
                ->distinct()->count('marker.request_key');
            $assessment = app(CalendarAmendmentActivation::class)->assess($draft, $base, $changed);
            $result = [...$empty, 'baseline' => ['id' => (int) $base->id, 'label' => $base->label, 'linked' => $lineage !== null],
                'added' => $added, 'removed' => $removed, 'guard_count' => $guardCount, ...$assessment];
            if ($changed === []) {
                return $result;
            }
            $ranges = DB::table('leave_request_days')->groupBy('revision_id')
                ->select('revision_id')->selectRaw('MIN(leave_date) AS starts_on, MAX(leave_date) AS ends_on');
            $candidates = DB::table('leave_requests as request')
                ->join('leave_request_revisions as revision', fn ($join) => $join
                    ->on('revision.request_id', '=', 'request.id')->on('revision.revision', '=', 'request.current_revision'))
                ->joinSub($ranges, 'period', fn ($join) => $join->on('period.revision_id', '=', 'revision.id'))
                ->leftJoin('leave_request_range_intents as intent', 'intent.revision_id', '=', 'revision.id')
                ->whereIn('request.leave_type', ['AL', 'EL'])
                ->where(function ($query) use ($changed): void {
                    foreach ($changed as $date) {
                        $query->orWhere(fn ($range) => $range->whereRaw('COALESCE(intent.starts_on, period.starts_on) <= ?', [$date])->whereRaw('COALESCE(intent.ends_on, period.ends_on) >= ?', [$date]));
                    }
                })
                ->orderBy('request.id')
                ->select(['request.id', 'request.request_key', 'request.status', 'request.leave_type',
                    'revision.id as revision_id', 'revision.requested_units', 'revision.reservation_id', 'intent.session_mode',
                    'request.attendance_review_required'])
                ->selectRaw('COALESCE(intent.starts_on, period.starts_on) AS starts_on, COALESCE(intent.ends_on, period.ends_on) AS ends_on');
            $total = (clone $candidates)->count();
            $page = min($page, max(1, (int) ceil($total / 10)));
            $records = $candidates->forPage($page, 10)->get();
            $slots = DB::table('leave_request_days')->whereIn('revision_id', $records->pluck('revision_id'))
                ->whereIn('leave_date', $added)->get(['revision_id', 'leave_date', 'session_code'])->groupBy('revision_id');
            $approvedRefunds=collect($assessment['approved_refunds']??[])->keyBy('key');
            $manualReviews = collect($assessment['review_cases'] ?? [])->keyBy('key');
            $commitmentReductions = collect($assessment['commitment_reductions'] ?? [])->keyBy('key');
            $elRequirements = collect($assessment['pending_el_requirements'] ?? [])->groupBy('request_key');
            $today = now('Asia/Kuala_Lumpur')->toDateString();
            $rows = $records->map(function ($row) use ($slots, $removed, $added,$approvedRefunds, $manualReviews, $today, $elRequirements, $commitmentReductions): array {
                $newHolidaySlots = $slots->get($row->revision_id, collect())->count();
                $removedWithin = array_values(array_filter($removed, fn ($date) => $date >= $row->starts_on && $date <= $row->ends_on));
                $action = match (true) {
                    in_array($row->status, ['REJECTED', 'CANCELLED'], true) => 'history',
                    in_array($row->status, ['WAITING_CANCELLATION', 'IN_PROCESS_CANCELLATION'], true) => 'defer',
                    $row->leave_type === 'EL' => 'hr_review',
                    $row->status === 'DRAFT' => 'recalculate_draft',
                    $row->status === 'APPROVED' => 'hr_review',
                    in_array($row->status, ['WAITING_UNIT_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_FINAL', 'WAITING_SECRETARY_FINAL'], true) => 'recalculate_pending',
                    default => 'hr_review',
                };
                // Calculate gross proposed units for known ranges only; never interpret
                // this as a refundable quantity or a posted balance.
                $proposed = null;
                if ($row->session_mode !== null) {
                    try {
                        $restoredUnits = 0;
                        foreach ($removedWithin as $date) {
                            $schedule = app(ConfirmedVersionLookup::class)->workingScheduleFor($date);
                            if (in_array((int) (new \DateTimeImmutable($date))->format('N'), $schedule->working_weekdays, true)) {
                                $restoredUnits += $row->session_mode === 'FULL' ? 2 : 1;
                            }
                        }
                        $proposed = (int) $row->requested_units - $newHolidaySlots + $restoredUnits;
                    } catch (\RuntimeException) {
                        // Missing schedule coverage: no guessed calculation.
                    }
                }
                $terminal = in_array($row->status, ['REJECTED', 'CANCELLED'], true);
                $pendingEl = $row->leave_type === 'EL' && in_array($row->status, [
                    'WAITING_UNIT_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_SUPPORT',
                    'WAITING_GENERAL_MANAGER_FINAL', 'WAITING_SECRETARY_FINAL',
                ], true);
                $elapsedImpact = collect([...$added, ...$removedWithin])->contains(fn ($date) =>
                    $date >= $row->starts_on && $date <= $row->ends_on && $date <= $today);
                $attendanceReview = ! $terminal && ($pendingEl || $elapsedImpact || (bool) $row->attendance_review_required);
                $sourceEvidence = null;
                if (! $terminal) {
                    $sourceEvidence = app(CalendarApprovedImpactEvidence::class)->inspect(
                        (int) $row->reservation_id, (int) $row->revision_id, [...$added, ...$removedWithin]
                    );
                }
                // A calendar estimate is not a finding of actual use or an authorized EL hold change.
                if ($attendanceReview) {
                    $proposed = null;
                }
                $refund=$approvedRefunds->get($row->request_key);
                $commitment=$commitmentReductions->get($row->request_key);
                $priorCommitment = (int) DB::table('leave_calendar_commitment_reductions')->where('revision_id',$row->revision_id)->sum('reduced_units');
                $priorRefund = DB::table('leave_calendar_approved_refunds')->where('revision_id',$row->revision_id)->selectRaw('COALESCE(SUM(annual_units + tabung_units),0) AS units')->value('units');
                return [
                    'approved_refund'=>$refund, 'commitment_reduction'=>$commitment,
                    'review_case' => $manualReviews->get($row->request_key),
                    'approved_source_evidence' => $sourceEvidence,
                    'pending_el_review' => $pendingEl,
                    'pending_el_confirmation_required' => $pendingEl && $elRequirements->has($row->request_key),
                    'attendance_review_required' => $attendanceReview,
                    'existing_attendance_review' => (bool) $row->attendance_review_required,
                    'cross_year' => substr($row->starts_on, 0, 4) !== substr($row->ends_on, 0, 4),
                    'affected_recorded_hold_units' => $sourceEvidence === null ? null : count(array_filter(
                        $sourceEvidence, fn ($slot) => $slot['state'] === 'ACTIVE_HOLD'
                    )),
                    'key' => $row->request_key, 'status' => $row->status, 'type' => $row->leave_type,
                    'start' => $row->starts_on, 'end' => $row->ends_on,
                    'recorded_units' => $refund['effective_before']??$commitment['effective_before']??((int) $row->requested_units - $priorCommitment - (int)$priorRefund), 'new_holiday_units' => $newHolidaySlots,
                    'removed_dates' => $removedWithin, 'action' => $commitment!==null?'reduce_commitment':($refund!==null?'approved_refund':($attendanceReview?'hr_review':$action)),
                    'proposed_units' => $refund['effective_after']??$commitment['effective_after']??(($priorCommitment>0||(int)$priorRefund>0)?null:$proposed),
                    'range_known' => $row->session_mode !== null,
                    'session_mode' => $row->session_mode,
                ];
            })->all();

            return [...$result, 'rows' => $rows, 'total' => $total, 'page' => $page];
        });
    }
}
