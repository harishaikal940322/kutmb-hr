<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** CT-DEC-010: decrease-only approved AL reconciliation, preserving the original approval. */
class CalendarApprovedReconciliation
{
    public function __construct(private LedgerPostedTotals $totals, private ConfirmedVersionLookup $lookup) {}

    public function plan(object $r, array $holidays, array $addedDates): ?array
    {
        $today=now('Asia/Kuala_Lumpur')->toDateString();
        $year=(int)substr($today,0,4);
        if ($r->leave_type!=='AL' || $r->status!=='APPROVED' || $r->starts_on<=$today
            || (int)substr($r->starts_on,0,4)!==$year || (int)substr($r->ends_on,0,4)!==$year
            || (bool)$r->attendance_review_required || (int)$r->requester_user_id===(int)auth()->id()
            || !in_array($r->session_mode,['FULL','AM','PM'],true)) {
            throw new DomainException('Cuti diluluskan di luar skop refund AL masa hadapan tahun semasa memerlukan semakan HR.');
        }
        $reservation=DB::table('leave_reservations')->where('id',$r->reservation_id)->first();
        if ($reservation===null || $reservation->status!=='COMMITTED' || (int)$reservation->employee_id!==(int)$r->employee_id
            || $reservation->request_key!==$r->request_key || (int)$reservation->revision!==(int)$r->revision
            || (int)$reservation->leave_year!==$year
            || DB::table('leave_annual_commitments')->where('reservation_id',$reservation->id)->exists()
            || DB::table('leave_request_partial_cancellations')->where('request_id',$r->id)->whereIn('status',['REQUESTED','HR_VERIFIED','CONFIRMED'])->exists()
            || ExitPositiveSettlementService::hasLivePayment((int)$r->employee_id)
            || DB::table('leave_exit_settlements')->where('employee_id',$r->employee_id)->exists()) {
            throw new DomainException('Reservation, pembatalan, komitmen atau penyelesaian baki memerlukan rekonsiliasi berasingan.');
        }
        $annual=DB::table('leave_annual_accounts')->where('id',$reservation->annual_account_id)->first();
        $tabung=DB::table('leave_tabung_accounts')->where('id',$reservation->tabung_account_id)->first();
        if ($annual===null || $tabung===null || (int)$annual->employee_id!==(int)$r->employee_id || (int)$tabung->employee_id!==(int)$r->employee_id
            || (int)$annual->leave_year!==$year || DB::table('leave_annual_year_closes')->where('annual_account_id',$annual->id)->exists()) {
            throw new DomainException('Akaun sumber tahun semasa belum dapat disahkan.');
        }
        $slots=DB::table('leave_request_days as d')
            ->join('leave_active_slots as s',fn($j)=>$j->on('s.leave_date','=','d.leave_date')->on('s.session_code','=','d.session_code')->where('s.reservation_id',$reservation->id))
            ->join('leave_reservation_slot_allocations as a',fn($j)=>$j->on('a.leave_date','=','d.leave_date')->on('a.session_code','=','d.session_code')->where('a.reservation_id',$reservation->id))
            ->where('d.revision_id',$r->revision_id)->orderBy('d.leave_date')->orderBy('d.session_code')
            ->get(['s.id as slot_id','s.employee_id','s.status','d.leave_date','d.session_code','a.id as allocation_id',
                'a.allocation_bucket','a.annual_account_id','a.tabung_account_id','a.source_year','a.leave_year','a.units']);
        if ($slots->count()!==(int)$reservation->requested_units
            || $slots->count()!==DB::table('leave_active_slots')->where('reservation_id',$reservation->id)->count()
            || $slots->count()!==DB::table('leave_reservation_slot_allocations')->where('reservation_id',$reservation->id)->count()
            || $slots->count()!==DB::table('leave_request_days')->where('revision_id',$r->revision_id)->count()) {
            throw new DomainException('Pemetaan sumber asal setiap sesi tidak lengkap.');
        }
        $event=DB::table('leave_reservation_events')->where('reservation_id',$reservation->id)->where('event_code','COMMITTED')->first();
        if ($event===null) throw new DomainException('Debit asal kelulusan tidak ditemui.');
        $entries=DB::table('leave_ledger_entries')->where('balance_operation_id',$event->balance_operation_id)->where('kind','approved_leave_use')->orderBy('id')->get();
        $allocations=DB::table('leave_reservation_slot_allocations')->where('reservation_id',$reservation->id)->orderBy('id')->get();
        $proof=app(LeaveBalanceTransactionService::class)->verifiedCalendarCancellationEvidence(
            $reservation,(object)['request_id'=>$r->id,'revision'=>$r->revision],$allocations,forUsage:true,lock:false);
        $priorDebits=$proof['debits'];
        $groups=[];$released=[];$committed=[];$all=[];
        foreach($slots as $slot) {
            $key=$slot->leave_date.':'.$slot->session_code;
            $isAnnual=$slot->allocation_bucket==='ANNUAL';
            if((int)$slot->units!==1 || (int)$slot->employee_id!==(int)$r->employee_id || (int)$slot->leave_year!==$year
                || !in_array($slot->session_code,['AM','PM'],true) || $slot->leave_date<$r->starts_on || $slot->leave_date>$r->ends_on
                || ($isAnnual ? ((int)$slot->annual_account_id!==(int)$annual->id || $slot->tabung_account_id!==null || $slot->source_year!==null)
                    : ($slot->allocation_bucket!=='TABUNG' || (int)$slot->tabung_account_id!==(int)$tabung->id || $slot->annual_account_id!==null || $slot->source_year===null))) {
                throw new DomainException('Sumber sesi asal tidak sepadan dengan akaun.');
            }
            $bucket=$isAnnual?'AL':'T:'.$slot->source_year;
            $groups[$bucket]=($groups[$bucket]??0)+1;
            $all[$key]=['slot_id'=>(int)$slot->slot_id,'allocation_id'=>(int)$slot->allocation_id,'date'=>$slot->leave_date,'session'=>$slot->session_code,'bucket'=>$bucket];
            $wasReleased=in_array((int)$slot->allocation_id,$proof['allocation_ids'],true);
            if($slot->status==='COMMITTED' && !$wasReleased) $committed[$key]=$all[$key];
            elseif($slot->status==='RELEASED' && $wasReleased) $released[$bucket]=($released[$bucket]??0)+1;
            else throw new DomainException('Sesi pernah diubah melalui proses lain; semakan HR diperlukan.');
        }
        if (($groups['AL']??0)!==(int)$reservation->annual_units || array_sum($groups)-($groups['AL']??0)!==(int)$reservation->tabung_units || count($groups)!==$entries->count()) {
            throw new DomainException('Jumlah debit asal tidak sepadan dengan reservation.');
        }
        $debits=[];
        foreach($groups as $bucket=>$units){
            $matches=$entries->filter(fn($entry)=>$bucket==='AL'
                ? ((int)$entry->annual_account_id===(int)$annual->id && $entry->tabung_account_id===null && $entry->source_year===null)
                : ((int)$entry->tabung_account_id===(int)$tabung->id && $entry->annual_account_id===null && (int)$entry->source_year===(int)substr($bucket,2)));
            $entry=$matches->first();
            if($matches->count()!==1 || (int)$entry->signed_half_day_units!==-$units || $entry->reverses_entry_id!==null) {
                throw new DomainException('Debit asal tidak sepadan dengan sesi.');
            }
            $expected=$priorDebits[(int)$entry->id]??[];
            $reversals=DB::table('leave_ledger_entries')->where('reverses_entry_id',$entry->id)->orderBy('id')->get();
            if(array_sum($expected)!==($released[$bucket]??0)||array_sum($expected)>$units
                ||$reversals->count()!==count($expected)||$reversals->contains(fn($e)=>
                    $e->kind!=='approved_leave_calendar_refund'||(int)$e->signed_half_day_units!==($expected[(int)$e->id]??0)
                    ||$e->annual_account_id!=$entry->annual_account_id||$e->tabung_account_id!=$entry->tabung_account_id||$e->source_year!=$entry->source_year)){
                throw new DomainException('Sejarah reversal tidak sepadan dengan bukti setiap sesi.');
            }
            unset($priorDebits[(int)$entry->id]);
            $debits[$bucket]=(int)$entry->id;
        }
        if($priorDebits!==[])throw new DomainException('Bukti reversal tidak berpaut kepada debit asal.');
        $new=[];
        try {
            $end=new DateTimeImmutable($r->ends_on);
            for($date=new DateTimeImmutable($r->starts_on);$date<=$end;$date=$date->modify('+1 day')){
                $value=$date->format('Y-m-d');
                $schedule=$this->lookup->workingScheduleFor($value);
                if(in_array($value,$holidays,true)||!in_array((int)$date->format('N'),$schedule->working_weekdays,true))continue;
                foreach($r->session_mode==='FULL'?['AM','PM']:[$r->session_mode] as $session)$new[$value.':'.$session]=true;
            }
        } catch(\RuntimeException){throw new DomainException('Jadual bekerja tidak lengkap.');}
        if(array_diff_key($new,$committed)!==[])throw new DomainException('Pindaan menambah sesi cuti yang diluluskan. Tiada debit automatik; semakan HR diperlukan.');
        $refund=array_values(array_diff_key($committed,$new));
        if($refund===[])return null;
        $amounts=[];
        foreach($refund as &$slot){
            if(!in_array($slot['date'],$holidays,true)||!in_array($slot['date'],$addedDates,true))throw new DomainException('Sesi yang hendak dipulangkan bukan cuti umum dalam pindaan.');
            $slot['debit_id']=$debits[$slot['bucket']];
            $amounts[$slot['bucket']]=($amounts[$slot['bucket']]??0)+1;
        }
        unset($slot);
        $tabungUnits=count($refund)-($amounts['AL']??0);
        $cap=$tabungUnits>0?(new TabungCapacity)->confirmedCapFor((int)$r->employee_id,$year):null;
        if($tabungUnits>0&&$cap===null)throw new DomainException('Sahkan had Tabung semasa sebelum refund.');
        return ['request'=>(array)$r,'annual_id'=>(int)$annual->id,'tabung_id'=>(int)$tabung->id,
            'slots'=>$refund,'amounts'=>$amounts,'annual_units'=>$amounts['AL']??0,'tabung_units'=>$tabungUnits,
            'cap'=>$cap,'prior_proof'=>$proof,'effective_before'=>count($committed),'effective_after'=>count($new)];
    }

    /** Preview sequential aggregate cap disposal, without writing the ledger. */
    public function project(array $plans): array
    {
        $balances=[];
        foreach($plans as &$plan){
            $plan['tabung_before']=null;$plan['burn_units']=0;
            if($plan['tabung_units']===0)continue;
            $id=$plan['tabung_id'];
            $before=$balances[$id]??(int)DB::table('leave_ledger_entries')->where('tabung_account_id',$id)->sum('signed_half_day_units');
            $this->totals->allocateTabungFifo($id,0);
            if($before<0||$before>$plan['cap'])throw new DomainException('Baki Tabung atau had semasa tidak konsisten.');
            $plan['tabung_before']=$before;
            $plan['burn_units']=max(0,$before+$plan['tabung_units']-$plan['cap']);
            $balances[$id]=$before+$plan['tabung_units']-$plan['burn_units'];
        }
        unset($plan);
        return $plans;
    }

    public function apply(int $versionId,int $actor,array $plans): void
    {
        if(DB::transactionLevel()<1||(int)auth()->id()!==$actor)throw new DomainException('Transaksi pengaktifan HR diperlukan.');
        $holidays=DB::table('leave_calendar_days')->where('calendar_version_id',$versionId)->whereNull('cancelled_at')->whereNull('cancelled_by')->pluck('date')->all();
        $source=DB::table('leave_calendar_supersessions')->where('replacement_version_id',$versionId)->value('source_version_id');
        if($source===null)throw new DomainException('Versi asal pindaan tidak ditemui.');
        $previous=DB::table('leave_calendar_days')->where('calendar_version_id',$source)->whereNull('cancelled_at')->whereNull('cancelled_by')->pluck('date')->all();
        $addedDates=array_values(array_diff($holidays,$previous));
        foreach($plans as $plan){
            $r=$plan['request'];
            $employee=DB::table('employees')->where('id',$r['employee_id'])->lockForUpdate()->first();
            $request=DB::table('leave_requests')->where('id',$r['id'])->lockForUpdate()->first();
            DB::table('leave_annual_accounts')->where('id',$plan['annual_id'])->lockForUpdate()->first();
            DB::table('leave_tabung_accounts')->where('id',$plan['tabung_id'])->lockForUpdate()->first();
            DB::table('leave_reservations')->where('id',$r['reservation_id'])->lockForUpdate()->first();
            if($employee===null||$request===null||$request->status!=='APPROVED'||(int)$request->current_revision!==(int)$r['revision']
                ||(bool)$request->attendance_review_required)throw new DomainException('Permohonan berubah semasa pengaktifan.');
            $fresh=$this->plan((object)$r,$holidays,$addedDates);
            $expected=$plan;unset($expected['tabung_before'],$expected['burn_units']);
            if($fresh!==$expected)throw new DomainException('Sumber refund berubah. Refresh preview.');
            if($plan['tabung_units']>0 && $this->totals->forAccounts($plan['annual_id'],$plan['tabung_id'])['tabung_half_day_units']!==$plan['tabung_before'])throw new DomainException('Baki Tabung berubah. Refresh preview.');
            if($plan['tabung_units']>0)$this->totals->allocateTabungFifo($plan['tabung_id'],0);
            $key='calendar-approved:'.$versionId.':'.$r['revision_id'];
            $op=DB::table('leave_balance_operations')->insertGetId(['employee_id'=>$employee->id,'actor_id'=>$actor,'operation_key'=>$key,
                'operation_type'=>'CALENDAR_REFUND','payload_hash'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR)),'created_at'=>now()]);
            $case=DB::table('leave_calendar_approved_refunds')->insertGetId(['calendar_version_id'=>$versionId,'request_id'=>$r['id'],
                'revision_id'=>$r['revision_id'],'reservation_id'=>$r['reservation_id'],'actor_id'=>$actor,'balance_operation_id'=>$op,
                'annual_units'=>$plan['annual_units'],'tabung_units'=>$plan['tabung_units'],'burn_units'=>$plan['burn_units'],'created_at'=>now()]);
            $refundEntries=[];
            foreach($plan['amounts'] as $bucket=>$units){
                $debit=collect($plan['slots'])->firstWhere('bucket',$bucket)['debit_id'];
                $refundEntries[$bucket]=DB::table('leave_ledger_entries')->insertGetId(['annual_account_id'=>$bucket==='AL'?$plan['annual_id']:null,
                    'tabung_account_id'=>$bucket==='AL'?null:$plan['tabung_id'],'balance_operation_id'=>$op,'actor_id'=>$actor,
                    'kind'=>'approved_leave_calendar_refund','signed_half_day_units'=>$units,'source_year'=>$bucket==='AL'?null:(int)substr($bucket,2),
                    'operation_key'=>$key.':'.$bucket,'reverses_entry_id'=>$debit]);
            }
            foreach($plan['slots'] as $slot){
                DB::table('leave_calendar_approved_refund_slots')->insert(['refund_id'=>$case,'slot_id'=>$slot['slot_id'],'allocation_id'=>$slot['allocation_id'],
                    'refund_entry_id'=>$refundEntries[$slot['bucket']],'created_at'=>now()]);
            }
            if($plan['burn_units']>0)foreach($this->totals->allocateTabungFifo($plan['tabung_id'],$plan['burn_units']) as $year=>$units){
                DB::table('leave_ledger_entries')->insert(['tabung_account_id'=>$plan['tabung_id'],'balance_operation_id'=>$op,'actor_id'=>$actor,
                    'kind'=>'tabung_calendar_refund_excess_disposal','signed_half_day_units'=>-$units,'source_year'=>$year,'operation_key'=>$key.':burn:'.$year]);
            }
            $released=DB::table('leave_active_slots')->where('reservation_id',$r['reservation_id'])->where('status','COMMITTED')
                ->whereIn('id',array_column($plan['slots'],'slot_id'))->update(['status'=>'RELEASED','active_slot_key'=>null,'resolved_at'=>now()]);
            if($released!==count($plan['slots']))throw new DomainException('Sesi refund tidak sepadan.');
            if($plan['tabung_units']>0 && $this->totals->forAccounts($plan['annual_id'],$plan['tabung_id'])['tabung_half_day_units']!==$plan['tabung_before']+$plan['tabung_units']-$plan['burn_units'])throw new DomainException('Baki selepas refund tidak sepadan.');
            if($plan['tabung_units']>0)$this->totals->allocateTabungFifo($plan['tabung_id'],0);
            DB::table('leave_calendar_approved_notices')->insert(['refund_id'=>$case,'recipient_id'=>$r['requester_user_id'],'event'=>'CALENDAR_APPROVED_REFUND',
                'request_reference'=>$r['request_key'],'message'=>'Cuti kekal diluluskan. Pindaan kalendar mengurangkan '.(count($plan['slots'])/2).' hari; refund AL '.($plan['annual_units']/2).' hari, Tabung '.($plan['tabung_units']/2).' hari, lebihan Tabung lupus '.($plan['burn_units']/2).' hari.','created_at'=>now()]);
            AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$actor,'action_code'=>'leave.calendar.approved_refunded','target_ref'=>'leave_request:'.$r['id'],'outcome'=>'SUCCESS',
                'metadata'=>['source'=>'calendar_draft_ui','correlation_id'=>$key,'changed_fields'=>['leave_ledger','calendar_refund_slots']]]);
        }
    }
}
