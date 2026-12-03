<?php

namespace App\Services\Leave;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Immutable HR report, never a payment, approval of leave or balance operation. */
class ExitFinalReportService
{
    public function __construct(private ExitLeavePlanner $planner, private LedgerPostedTotals $totals) {}

    public function snapshot(object $employee, object $case): array
    {
        if ($employee->service_end !== $case->official_end || $case->official_end >= now('Asia/Kuala_Lumpur')->toDateString()) {
            throw new DomainException('Laporan akhir hanya selepas tarikh tamat rasmi berlalu dan masih sepadan.');
        }
        $plan = $this->planner->preview($employee,$case);
        if ($plan['reason'] !== null || $plan['remaining_days_units'] === null || $plan['residual_deficit'] === null) {
            throw new DomainException($plan['reason'] ?? 'Pengiraan akhir belum lengkap.');
        }
        $year = (int) substr($case->official_end,0,4);
        $annual = DB::table('leave_annual_accounts')->where('employee_id',$employee->id)->where('leave_year',$year)->first();
        $tabung = DB::table('leave_tabung_accounts')->where('employee_id',$employee->id)->first();
        if ($annual === null || $tabung === null) throw new DomainException('Akaun baki tidak lengkap.');
        if (DB::table('leave_active_slots')->where('employee_id',$employee->id)->where('status','COMMITTED')->where('leave_date','>',$case->official_end)->exists()) {
            throw new DomainException('Cuti diluluskan selepas tamat rasmi perlu diselesaikan.');
        }
        $slots = DB::table('leave_active_slots')->where('employee_id',$employee->id)->where('status','COMMITTED')
            ->whereBetween('leave_date',[$year.'-01-01',$case->official_end])->orderBy('id')->get(['id','reservation_id','leave_date','session_code'])->map(fn ($row)=>(array)$row)->all();
        $ledger = DB::table('leave_ledger_entries')->where(fn ($q)=>$q->where('annual_account_id',$annual->id)->orWhere('tabung_account_id',$tabung->id))
            ->orderBy('id')->get(['id','kind','signed_half_day_units','annual_account_id','tabung_account_id','source_year'])->map(fn ($row)=>(array)$row)->all();
        $annualUsed = $plan['credited'] - $plan['annual_posted'];
        if ($annualUsed < 0) throw new DomainException('Sejarah penggunaan AL tidak konsisten.');
        $payoutAnnual = max(0,$plan['annual_projected']);
        $payoutTabung = $plan['tabung_posted']-$plan['offset'];
        return [
            'exit_type'=>$case->exit_type,'notice_received_on'=>$case->notice_received_on,'official_end'=>$case->official_end,
            'annual_account_id'=>(int)$annual->id,'tabung_account_id'=>(int)$tabung->id,
            'rate_units'=>$plan['rate'],'eligible_months'=>$plan['months'],'credited_units'=>$plan['credited'],'final_entitlement_units'=>$plan['final_entitlement'],
            'annual_posted'=>$plan['annual_posted'],'tabung_posted'=>$plan['tabung_posted'],'annual_projected'=>$plan['annual_projected'],
            'annual_usage_net_units'=>$annualUsed,'approved_units'=>count($slots),'offset_units'=>$plan['offset'],
            'offset_sources'=>$this->totals->allocateTabungFifo((int)$tabung->id,$plan['offset']),
            'residual_deficit_units'=>$plan['residual_deficit'],
            'payout_annual_units'=>$payoutAnnual,'payout_tabung_units'=>$payoutTabung,'payout_units'=>$payoutAnnual+$payoutTabung,
            'slot_hash'=>hash('sha256',json_encode($slots,JSON_THROW_ON_ERROR)),
            'ledger_hash'=>hash('sha256',json_encode($ledger,JSON_THROW_ON_ERROR)),
        ];
    }

    public function fingerprint(array $snapshot): string { return hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR)); }

    public function assertAttendance(object $employee,object $case,array $snapshot,?string $last,int $used): void
    {
        if ($used !== $snapshot['approved_units']) throw new DomainException('Penggunaan sebenar tidak sepadan dengan sesi komited. Selesaikan rekonsiliasi dahulu.');
        if ($last !== null && ($last < $employee->service_start || $last > $case->official_end
            || DB::table('leave_active_slots')->where('employee_id',$employee->id)->where('leave_date',$last)->where('status','COMMITTED')->count() >= 2)) {
            throw new DomainException('Tarikh terakhir hadir tidak sepadan dengan rekod perkhidmatan atau cuti sehari penuh.');
        }
    }
}
