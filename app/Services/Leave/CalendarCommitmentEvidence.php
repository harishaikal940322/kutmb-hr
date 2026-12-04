<?php

namespace App\Services\Leave;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Original commitment units remain immutable. Only proven released slots reduce the effective amount. */
class CalendarCommitmentEvidence
{
    public function inspect(object $commitment): array
    {
        $cases=DB::table('leave_calendar_commitment_reductions')->where('commitment_id',$commitment->id)->orderBy('id')->get()->keyBy('id');
        if($cases->isEmpty()) return ['units'=>0,'allocation_ids'=>[],'slot_ids'=>[]];
        $proof=DB::table('leave_calendar_commitment_reduction_slots as f')
            ->join('leave_calendar_commitment_reductions as c','c.id','=','f.reduction_id')
            ->join('leave_reservation_slot_allocations as a','a.id','=','f.allocation_id')
            ->join('leave_active_slots as s','s.id','=','f.slot_id')
            ->join('leave_balance_operations as op','op.id','=','c.balance_operation_id')
            ->where('c.commitment_id',$commitment->id)->orderBy('f.id')
            ->get(['f.reduction_id','f.slot_id','f.allocation_id','a.reservation_id as allocation_reservation','a.allocation_bucket',
                'a.annual_account_id','a.tabung_account_id','a.source_year','a.units','a.leave_date as allocation_date','a.session_code as allocation_session',
                's.reservation_id as slot_reservation','s.leave_date','s.session_code','s.status','s.active_slot_key',
                'op.operation_type','op.actor_id','op.id as operation_id']);
        $counts=[];$slots=[];$allocations=[];$running=(int)$commitment->units;
        foreach($cases as $case){
            if((int)$case->reservation_id!==(int)$commitment->reservation_id
                || (int)$case->before_units!==$running || (int)$case->reduced_units<1
                || (int)$case->after_units!==$running-(int)$case->reduced_units || (int)$case->after_units<0) {
                throw new DomainException('Sejarah pengurangan komitmen tidak sepadan.');
            }
            $running=(int)$case->after_units;
        }
        foreach($proof as $f){
            $case=$cases->get($f->reduction_id);
            if($case===null || (int)$f->allocation_reservation!==(int)$commitment->reservation_id
                || (int)$f->slot_reservation!==(int)$commitment->reservation_id || $f->allocation_bucket!=='ANNUAL'
                || (int)$f->annual_account_id!==(int)$commitment->annual_account_id || $f->tabung_account_id!==null || $f->source_year!==null
                || (int)$f->units!==1 || $f->allocation_date!==$f->leave_date || $f->allocation_session!==$f->session_code
                || $f->status!=='RELEASED' || $f->active_slot_key!==null || $f->operation_type!=='CALENDAR_COMMITMENT'
                || (int)$f->actor_id!==(int)$case->actor_id || isset($slots[$f->slot_id]) || isset($allocations[$f->allocation_id])
                || DB::table('leave_ledger_entries')->where('balance_operation_id',$f->operation_id)->exists()) {
                throw new DomainException('Bukti sesi komitmen dilepaskan tidak lengkap.');
            }
            $counts[$case->id]=($counts[$case->id]??0)+1;
            $slots[$f->slot_id]=true;$allocations[$f->allocation_id]=true;
        }
        foreach($cases as $case)if(($counts[$case->id]??0)!==(int)$case->reduced_units)throw new DomainException('Jumlah bukti sesi komitmen tidak sepadan.');
        if(count($slots)!==(int)$commitment->units-$running)throw new DomainException('Jumlah pengurangan komitmen tidak sepadan.');
        if($commitment->status==='COMMITTED' && $running<1)throw new DomainException('Komitmen sifar mesti dibatalkan.');
        if($running===0 && ($commitment->status!=='CANCELLED' || (int)$commitment->cancel_operation_id!==(int)$cases->last()->balance_operation_id)) {
            throw new DomainException('Penutupan komitmen sifar tidak sepadan dengan pengurangan asal.');
        }
        return ['units'=>count($slots),'allocation_ids'=>array_map('intval',array_keys($allocations)),'slot_ids'=>array_map('intval',array_keys($slots))];
    }

    public function effectiveUnits(object $commitment): int
    {
        return (int)$commitment->units-$this->inspect($commitment)['units'];
    }

    public function committedUnits(int $annualAccountId): int
    {
        return (int)DB::table('leave_annual_commitments')->where('annual_account_id',$annualAccountId)
            ->where('status','COMMITTED')->orderBy('id')->get()->sum(fn($commitment)=>$this->effectiveUnits($commitment));
    }
}
