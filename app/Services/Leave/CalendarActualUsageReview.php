<?php

namespace App\Services\Leave;

use DomainException;
use Illuminate\Support\Facades\DB;

/** CT-DEC-010/034: HR findings for elapsed original sessions; no balance posting authority. */
class CalendarActualUsageReview
{
    /** Identify the exact original committed sessions that have fully elapsed. */
    private function eligible(array $snapshot, object $request, string $kind, bool $lock = false): array
    {
        $blocked = fn (string $reason): array => ['slots' => [], 'reason' => $reason];
        $status = $request->current_status ?? $request->status;
        if (! in_array($kind, ['APPROVED_REVIEW', 'EL_REVIEW', 'CANCELLATION_PENDING'], true)
            || $status !== 'APPROVED' || (int) $request->current_revision !== (int) $snapshot['revision']) {
            return $blocked('Pengesahan ini untuk sesi asal yang masih diluluskan; tunggu proses pembatalan atau semakan lain selesai.');
        }
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $original = array_values(array_filter($snapshot['slots'], fn ($slot) =>
            $slot['leave_date'] < $today && $slot['status'] === 'COMMITTED'
                && in_array($slot['leave_date'],$snapshot['added_dates'],true)));
        if ($original === []) return $blocked('Tiada sesi asal COMMITTED pada hari yang telah berlalu. Sesi hari ini boleh disemak selepas tamat hari.');
        $reservationQuery = DB::table('leave_reservations')->where('id', $snapshot['reservation_id']);
        if ($lock) $reservationQuery->lockForUpdate();
        $reservation = $reservationQuery->first();
        if ($reservation === null || $reservation->status !== 'COMMITTED'
            || (int) $reservation->employee_id !== (int) $snapshot['employee_id']
            || $reservation->request_key !== $snapshot['request_key'] || (int) $reservation->revision !== (int) $snapshot['revision']) {
            return $blocked('Reservation asal tidak sepadan.');
        }
        $slots = [];
        foreach ($original as $old) {
            $query = DB::table('leave_active_slots')->where('id', $old['id']);
            if ($lock) $query->lockForUpdate();
            $slot = $query->first();
            $allocationQuery = DB::table('leave_reservation_slot_allocations')->where('reservation_id', $reservation->id)
                ->where('leave_date', $old['leave_date'])->where('session_code', $old['session_code']);
            if ($lock) $allocationQuery->lockForUpdate();
            $allocations = $allocationQuery->get();
            $a = $allocations->first();
            if ($slot === null || $slot->status !== 'COMMITTED' || (int) $slot->reservation_id !== (int) $reservation->id
                || (int) $slot->employee_id !== (int) $snapshot['employee_id']
                || $slot->leave_date !== $old['leave_date'] || $slot->session_code !== $old['session_code']
                || $allocations->count() !== 1 || (int) $a->units !== 1 || ! in_array($a->allocation_bucket, ['ANNUAL','TABUNG'], true)
                || $a->allocation_bucket !== $old['allocation_bucket'] || (int) $a->leave_year !== (int) $old['leave_year']
                || ($a->source_year === null ? null : (int) $a->source_year) !== ($old['source_year'] === null ? null : (int) $old['source_year'])
                || ! DB::table('leave_request_days')->where('revision_id', $snapshot['revision_id'])
                    ->where('leave_date', $slot->leave_date)->where('session_code', $slot->session_code)->exists()) {
                return $blocked('Sesi atau sumber asal telah berubah/tidak lengkap. Semak rekod transaksi sebelum merekod dapatan baharu.');
            }
            $slots[] = ['slot_id' => (int) $slot->id, 'allocation_id' => (int) $a->id, 'date' => $slot->leave_date,
                'session' => $slot->session_code, 'bucket' => $a->allocation_bucket, 'leave_year' => (int) $a->leave_year,
                'source_year' => $a->source_year === null ? null : (int) $a->source_year];
        }
        return ['slots' => $slots, 'reason' => null];
    }

    public function view(array $snapshot, object $request, bool $canAct, object $actions): array
    {
        $eligible = $this->eligible($snapshot, $request, $request->kind);
        $history = DB::table('leave_calendar_usage_findings as f')
            ->join('leave_calendar_review_actions as a', 'a.id', '=', 'f.action_id')
            ->whereIn('f.action_id', $actions->where('action','VERIFY_USAGE')->pluck('id'))
            ->orderBy('f.action_id')->orderBy('f.slot_id')
            ->get(['f.action_id','f.slot_id','f.leave_date as date','f.session_code as session','f.finding','f.evidence_reference',
                'a.actor_id','a.created_at']);
        return ['slots' => $eligible['slots'], 'reason' => $canAct ? $eligible['reason'] : 'Kes ditutup atau tindakan tidak dibenarkan.',
            'can_record' => $canAct && $eligible['reason'] === null, 'history' => $history];
    }

    private function normalize(array $findings): array
    {
        $normalized = [];
        foreach ($findings as $finding) {
            $id = (int) $finding['slot_id'];
            $ref = trim($finding['evidence_reference']);
            if ($id < 1 || isset($normalized[$id]) || ! in_array($finding['finding'], ['USED','NOT_USED','UNCONFIRMED'], true)
                || $ref === '' || mb_strlen($ref) > 120) {
                throw new DomainException('Setiap sesi memerlukan dapatan dan rujukan bukti yang sah.');
            }
            $normalized[$id] = ['slot_id' => $id, 'finding' => $finding['finding'], 'evidence_reference' => $ref];
        }
        ksort($normalized);
        return array_values($normalized);
    }

    public function assertReplay(int $actionId, array $findings): void
    {
        $stored = DB::table('leave_calendar_usage_findings')->where('action_id', $actionId)->orderBy('slot_id')
            ->get(['slot_id','finding','evidence_reference'])->map(fn ($row) => [
                'slot_id' => (int) $row->slot_id, 'finding' => $row->finding, 'evidence_reference' => $row->evidence_reference,
            ])->all();
        if ($stored !== $this->normalize($findings)) throw new DomainException('Kunci tindakan telah digunakan dengan dapatan lain.');
    }

    public function prepare(array $snapshot, object $request, object $case, array $findings): array
    {
        if (DB::transactionLevel() < 1 || ! app()->environment(['local','testing'])) throw new DomainException('Transaksi semakan HR diperlukan.');
        $eligible = $this->eligible($snapshot, $request, $case->kind, true);
        if ($eligible['reason'] !== null) throw new DomainException($eligible['reason']);
        $slots = collect($eligible['slots'])->keyBy('slot_id');
        $normalized = $this->normalize($findings);
        if ($slots->count() !== count($normalized)) throw new DomainException('Rekod dapatan bagi semua sesi layak. Refresh jika sesi berubah.');
        $rows = [];
        foreach ($normalized as $finding) {
            $slot = $slots->get($finding['slot_id']);
            if ($slot === null) throw new DomainException('Sesi bukan daripada kes ini.');
            $rows[] = ['slot_id' => $slot['slot_id'], 'allocation_id' => $slot['allocation_id'], 'leave_date' => $slot['date'],
                'session_code' => $slot['session'], 'finding' => $finding['finding'], 'evidence_reference' => $finding['evidence_reference'],
                'source_snapshot' => json_encode($slot, JSON_THROW_ON_ERROR)];
        }
        return $rows;
    }

    public function persist(int $actionId, array $rows): void
    {
        if (DB::transactionLevel() < 1 || $rows === []) throw new DomainException('Dapatan sesi diperlukan.');
        DB::table('leave_calendar_usage_findings')->insert(array_map(fn ($row) => [
            ...$row, 'action_id' => $actionId, 'created_at' => now(),
        ], $rows));
    }
}
