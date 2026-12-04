<?php

namespace App\Services\Leave;

use Illuminate\Support\Facades\DB;

/** Read-only evidence for affected sessions, including pending holds; not evidence of actual attendance or authority to post. */
class CalendarApprovedImpactEvidence
{
    public function inspect(int $reservationId, int $revisionId, array $changedDates): array
    {
        $rows = DB::table('leave_request_days as day')
            ->leftJoin('leave_active_slots as slot', fn ($join) => $join
                ->on('slot.leave_date', '=', 'day.leave_date')->on('slot.session_code', '=', 'day.session_code')
                ->where('slot.reservation_id', $reservationId))
            ->leftJoin('leave_reservation_slot_allocations as allocation', fn ($join) => $join
                ->on('allocation.leave_date', '=', 'day.leave_date')->on('allocation.session_code', '=', 'day.session_code')
                ->where('allocation.reservation_id', $reservationId))
            ->where('day.revision_id', $revisionId)->whereIn('day.leave_date', $changedDates)
            ->orderBy('day.leave_date')->orderBy('day.session_code')
            ->get(['day.leave_date', 'day.session_code', 'slot.status', 'allocation.allocation_bucket',
                'allocation.leave_year', 'allocation.source_year', 'allocation.units']);
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        return $rows->map(function ($row) use ($today): array {
            $valid = (int) $row->units === 1 && in_array($row->allocation_bucket, ['ANNUAL', 'TABUNG'], true)
                && $row->leave_year !== null && ($row->allocation_bucket !== 'TABUNG' || $row->source_year !== null);
            return [
                'date' => $row->leave_date, 'session' => $row->session_code,
                'bucket' => $valid ? $row->allocation_bucket : null,
                'leave_year' => $valid ? (int) $row->leave_year : null,
                'started_or_elapsed' => $row->leave_date <= $today,
                'source_year' => $valid ? (int) ($row->source_year ?? $row->leave_year) : null,
                'state' => match (true) {
                    $row->status === 'RELEASED' => 'RELEASED',
                    $row->status === 'ACTIVE' && $valid => 'ACTIVE_HOLD',
                    $row->status === 'COMMITTED' && $valid => 'REVIEW_REQUIRED',
                    default => 'UNKNOWN',
                },
            ];
        })->all();
    }
}
