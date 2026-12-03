<?php

namespace App\Services\Leave;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Advisory exit planning; never posts credits, approves leave or authorizes payment. */
class ExitLeavePlanner
{
    public function __construct(private LedgerPostedTotals $totals, private AnnualEntitlementCalculator $calculator, private ConfirmedVersionLookup $lookup) {}

    public function preview(object $employee, object $case): array
    {
        $today = CarbonImmutable::now('Asia/Kuala_Lumpur')->startOfDay();
        $end = CarbonImmutable::parse($case->official_end, 'Asia/Kuala_Lumpur')->startOfDay();
        $year = (int) $end->format('Y');
        $result = ['as_of' => $today->toDateString(), 'reason' => null, 'annual_posted' => null, 'tabung_posted' => null,
            'credited' => null, 'rate' => null, 'months' => null, 'final_entitlement' => null, 'annual_projected' => null,
            'offset' => null, 'residual_deficit' => null, 'pending_count' => 0, 'approved_slots' => 0,
            'available_workdays' => null, 'annual_plan' => null, 'tabung_plan' => null, 'remaining_days_units' => null,
            'leave_start' => null, 'leave_start_session' => null, 'last_work_date' => null, 'last_work_session' => null,
            'settlement_id' => null, 'calendar_versions' => []];
        if ($employee->service_end !== $case->official_end || (int) $today->format('Y') !== $year) {
            return [...$result, 'reason' => 'Tarikh rasmi tidak lagi sepadan atau tahun tamat bukan tahun semasa. Semakan HR diperlukan.'];
        }
        $annual = DB::table('leave_annual_accounts')->where('employee_id', $employee->id)->where('leave_year', $year)->lockForUpdate()->first();
        $tabung = DB::table('leave_tabung_accounts')->where('employee_id', $employee->id)->lockForUpdate()->first();
        $result['pending_count'] = DB::table('leave_requests')->where('employee_id', $employee->id)
            ->whereNotIn('status', ['APPROVED','REJECTED','CANCELLED','WITHDRAWN'])->count();
        $result['approved_slots'] = DB::table('leave_active_slots')->where('employee_id', $employee->id)
            ->where('status', 'COMMITTED')->whereBetween('leave_date', [$year.'-01-01', $case->official_end])->count();
        if ($annual === null || $tabung === null) return [...$result, 'reason' => 'Akaun AL dan Tabung belum lengkap.'];
        $posted = $this->totals->forAccounts((int) $annual->id, (int) $tabung->id);
        $result['annual_posted'] = $posted['annual_half_day_units'];
        $result['tabung_posted'] = $posted['tabung_half_day_units'];
        if (ExitPositiveSettlementService::hasClosedPayment((int)$employee->id)) return [...$result,'reason'=>'Baki positif sudah ditutup melalui penyelesaian disahkan.'];
        $existing = DB::table('leave_exit_settlements')->where('annual_account_id', $annual->id)->first();
        if ($existing !== null) return [...$result, 'settlement_id' => $existing->id, 'reason' => 'Kes penyelesaian telah wujud. Semak rekod tersebut; jangan kira prorata kedua kali.'];
        $rates = DB::table('leave_tabung_cap_confirmations')->where('annual_account_id', $annual->id)->get();
        $confirmation = DB::table('leave_annual_entitlement_confirmations')->where('annual_account_id', $annual->id)->first();
        if ($rates->count() !== 1 || $rates->first()->effective_from !== $year.'-01-01' || $confirmation === null
            || DB::table('leave_annual_year_closes')->where('annual_account_id', $annual->id)->exists()) {
            return [...$result, 'reason' => 'Kadar tahunan tunggal, kredit disahkan dan akaun tahun terbuka diperlukan.'];
        }
        $rate = (int) $rates->first()->annual_rate_units;
        $credited = (int) $confirmation->confirmed_half_day_units;
        $result['rate'] = $rate;
        $result['credited'] = $credited;
        try {
            $opening = $this->calculator->calculate($employee->service_start, null, $year, $rate);
            $final = $this->calculator->calculate($employee->service_start, $case->official_end, $year, $rate);
            $entries = DB::table('leave_ledger_entries')->where('annual_account_id', $annual->id);
            if ($opening['prorated_half_day_units'] !== $credited || $final['prorated_half_day_units'] > $credited
                || (clone $entries)->where('kind','annual_entitlement_credit')->where('signed_half_day_units',$credited)->count() !== 1
                || (clone $entries)->whereNotIn('kind',['annual_entitlement_credit','approved_leave_use','rejected_el_absence_use','approved_leave_cancellation','approved_leave_partial_cancellation','approved_leave_calendar_refund'])->exists()) {
                throw new DomainException('Sejarah kredit/pelarasan memerlukan semakan HR.');
            }
            $result['months'] = $final['eligible_months'];
            $result['final_entitlement'] = $final['prorated_half_day_units'];
            $result['annual_projected'] = $result['annual_posted'] - ($credited - $result['final_entitlement']);
            if ($result['pending_count'] || $this->totals->pendingAnnualUnits((int) $annual->id) !== 0
                || array_sum($this->totals->pendingTabungBySource((int) $tabung->id)) !== 0
                || DB::table('leave_reservations')->where('employee_id',$employee->id)->where('status','ACTIVE')->exists()
                || DB::table('leave_balance_adjustments')->where('employee_id',$employee->id)->where('status','PENDING')->exists()
                || DB::table('leave_annual_commitments')->whereIn('annual_account_id',DB::table('leave_annual_accounts')->where('employee_id',$employee->id)->select('id'))->where('status','COMMITTED')->exists()
                || DB::table('leave_request_partial_cancellations as p')->join('leave_requests as q','q.id','=','p.request_id')->where('q.employee_id',$employee->id)->whereIn('p.status',['REQUESTED','HR_VERIFIED'])->exists()
                || DB::table('leave_attendance_reviews as review')->join('leave_request_revisions as rev','rev.id','=','review.revision_id')->join('leave_requests as request','request.id','=','rev.request_id')->where('request.employee_id',$employee->id)
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('leave_attendance_review_outcomes as outcome')->whereColumn('outcome.review_id','review.id')->where('outcome.finding','NO_ABSENCE_CONFIRMED'))->exists()) {
                throw new DomainException('Selesaikan permohonan pending, pelarasan, pembatalan dan semakan penggunaan dahulu.');
            }
            foreach (DB::table('leave_annual_accounts')->where('employee_id',$employee->id)->where('id','<>',$annual->id)->pluck('id') as $other) {
                if ((int) DB::table('leave_ledger_entries')->where('annual_account_id',$other)->sum('signed_half_day_units') !== 0
                    || $this->totals->pendingAnnualUnits((int) $other) !== 0) throw new DomainException('Baki tahun lain perlu disemak.');
            }
            if ($result['tabung_posted'] < 0) throw new DomainException('Baki Tabung tidak konsisten.');
            // Validate source-year balances before using the aggregate, not just the requested offset.
            $this->totals->allocateTabungFifo((int) $tabung->id, $result['tabung_posted']);
            $result['offset'] = min(max(0, -$result['annual_projected']), $result['tabung_posted']);
            $result['residual_deficit'] = max(0,-$result['annual_projected']-$result['offset']);
            $freeAnnual = max(0,$result['annual_projected']);
            $freeTabung = $result['tabung_posted']-$result['offset'];
            $earliest = max($today->addDay()->toDateString(), $employee->service_start, $case->notice_received_on ?? $year.'-01-01');
            if (DB::table('leave_active_slots')->where('employee_id',$employee->id)->where('status','COMMITTED')->where('leave_date','>=',$today->toDateString())->exists()) {
                throw new DomainException('Cuti diluluskan hari ini atau selepasnya perlu disemak sebelum cadangan tarikh baharu.');
            }
            $dates = [];
            $versions = [];
            for ($date = $end; $date->toDateString() >= $earliest; $date = $date->subDay()) {
                $value = $date->toDateString();
                $schedule = $this->lookup->workingScheduleFor($value);
                $weekdays = $schedule->working_weekdays; sort($weekdays);
                if ($weekdays !== [1,2,3,4,5]) throw new DomainException('Jadual bekerja bukan Isnin hingga Jumaat. Semakan HR diperlukan.');
                $calendar = $this->lookup->calendarFor($value);
                $versions[(int) $calendar['version']->id] = (int) $calendar['version']->id;
                if (in_array($date->dayOfWeekIso,$weekdays,true) && ! in_array($value,$calendar['holidays'],true)) {
                    $dates[] = ['date'=>$value,'session'=>'PM'];
                    $dates[] = ['date'=>$value,'session'=>'AM'];
                }
            }
            $units = min(count($dates), $freeAnnual + $freeTabung);
            $result['available_workdays'] = count($dates)/2;
            $result['annual_plan'] = min($units,$freeAnnual);
            $result['tabung_plan'] = $units-$result['annual_plan'];
            $result['remaining_days_units'] = $freeAnnual+$freeTabung-$units;
            $result['calendar_versions'] = array_values($versions);
            if ($units > 0) {
                $result['leave_start'] = $dates[$units-1]['date'];
                $result['leave_start_session'] = $dates[$units-1]['session'];
            }
            if (isset($dates[$units])) {
                $result['last_work_date'] = $dates[$units]['date'];
                $result['last_work_session'] = $dates[$units]['session'];
            }
        } catch (RuntimeException $e) {
            $result['reason'] = 'Kalendar/jadual atau rekod belum lengkap. Semak konfigurasi dan rekod HR.';
        } catch (DomainException $e) {
            $result['reason'] = $e->getMessage();
        }
        return $result;
    }
}
