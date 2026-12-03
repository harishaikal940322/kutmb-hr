<?php
namespace App\Services\Leave;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Called within an authorized employee-locked transaction. External payment evidence only. */
class ExitPositiveSettlementService
{
    public function __construct(private LedgerPostedTotals $totals, private ExitFinalReportService $reports) {}

    public static function hasLivePayment(int $employeeId): bool
    {
        return Schema::hasTable('employee_exit_positive_payment_decisions') && DB::table('employee_exit_positive_payments as p')
            ->leftJoin('employee_exit_positive_payment_decisions as d','d.payment_id','=','p.id')->where('p.employee_id',$employeeId)
            ->where(fn($q)=>$q->whereNull('d.decision')->orWhere('d.decision','APPROVED'))->exists();
    }

    public static function hasClosedPayment(int $employeeId): bool
    {
        return Schema::hasTable('employee_exit_positive_payment_decisions') && DB::table('employee_exit_positive_payments as p')
            ->join('employee_exit_positive_payment_decisions as d','d.payment_id','=','p.id')->where('p.employee_id',$employeeId)->where('d.decision','APPROVED')->exists();
    }

    public function confirmedSnapshot(object $employee,object $case): array
    {
        if (DB::table('leave_exit_settlements')->where('employee_id',$employee->id)->exists()) throw new DomainException('Kes penyelesaian negatif sudah wujud. Jangan posting dua kali.');
        $confirmation=DB::table('employee_exit_report_amendment_confirmations')->where('case_id',$case->id)->orderByDesc('id')->first()
            ?? DB::table('employee_exit_report_confirmations')->where('case_id',$case->id)->first();
        $report=$confirmation===null?null:DB::table('employee_exit_final_reports')->where('case_id',$case->id)->where('id',$confirmation->report_id)->first();
        if($report===null)throw new DomainException('Laporan akhir belum disahkan.');
        $s=$this->reports->snapshot($employee,$case);
        if(!hash_equals($report->snapshot_hash,$this->reports->fingerprint($s)))throw new DomainException('Sumber laporan berubah; pindaan laporan diperlukan.');
        $this->reports->assertAttendance($employee,$case,$s,$report->last_attended_on,(int)$report->verified_approved_units);
        if($s['payout_units']<=0 || $s['residual_deficit_units']!==0)throw new DomainException('Tiada baki positif yang boleh ditutup melalui laluan ini.');
        return [$report,$s];
    }

    public function post(object $employee,object $case,object $payment,int $actor): int
    {
        if(DB::transactionLevel()<1 || (int)$payment->prepared_by===$actor || self::hasClosedPayment((int)$employee->id))throw new DomainException('Pengesahan bebas dan transaksi terkunci diperlukan.');
        [$report,$s]=$this->confirmedSnapshot($employee,$case);
        if((int)$payment->report_id!==(int)$report->id || !hash_equals($payment->snapshot_hash,$report->snapshot_hash)
            || (int)$payment->annual_units!==$s['payout_annual_units'] || (int)$payment->tabung_units!==$s['payout_tabung_units'])throw new DomainException('Bukti pembayaran tidak sepadan dengan laporan aktif.');
        $all=$this->totals->allocateTabungFifo($s['tabung_account_id'],$s['tabung_posted']);
        $offset=$s['offset_sources'];$remaining=$all;
        foreach($offset as $year=>$units){
            if(($remaining[$year]??0)<$units)throw new DomainException('Sumber offset berubah.');
            $remaining[$year]-=$units;
        }
        if(array_sum($remaining)!==$s['payout_tabung_units'] || array_sum($offset)!==$s['offset_units'])throw new DomainException('Sumber Tabung tidak sepadan.');
        $key='exit-positive:'.$payment->id;
        $op=DB::table('leave_balance_operations')->insertGetId(['employee_id'=>$employee->id,'actor_id'=>$actor,'operation_key'=>$key,
            'operation_type'=>'EXIT_POSITIVE','payload_hash'=>hash('sha256',json_encode([$payment->id,$report->snapshot_hash,$actor],JSON_THROW_ON_ERROR)),'created_at'=>now()]);
        $entry=function(?int $annual,?int $tabung,int $units,string $kind,?int $year,string $suffix)use($op,$actor,$key):void{
            if($units===0)return;
            DB::table('leave_ledger_entries')->insert(['balance_operation_id'=>$op,'actor_id'=>$actor,'operation_key'=>$key.':'.$suffix,
                'annual_account_id'=>$annual,'tabung_account_id'=>$tabung,'signed_half_day_units'=>$units,'kind'=>$kind,'source_year'=>$year]);
        };
        $entry($s['annual_account_id'],null,-($s['credited_units']-$s['final_entitlement_units']),'exit_prorata_reduction',null,'prorata');
        foreach($offset as $year=>$units)$entry(null,$s['tabung_account_id'],-$units,'exit_tabung_offset_out',(int)$year,'offset:'.$year);
        $entry($s['annual_account_id'],null,$s['offset_units'],'exit_tabung_offset_in',null,'offset:annual');
        $entry($s['annual_account_id'],null,-$s['payout_annual_units'],'exit_payout_annual',null,'payout:annual');
        foreach($remaining as $year=>$units)$entry(null,$s['tabung_account_id'],-$units,'exit_payout_tabung',(int)$year,'payout:'.$year);
        $posted=$this->totals->forAccounts($s['annual_account_id'],$s['tabung_account_id']);
        if($posted['annual_half_day_units']!==0 || $posted['tabung_half_day_units']!==0)throw new DomainException('Baki akhir tidak sifar; transaksi dibatalkan.');
        return $op;
    }
}
