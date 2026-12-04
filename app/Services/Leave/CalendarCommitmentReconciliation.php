<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** Pure decreases of future annual-only slots, partitioned by posted debit versus unposted commitment. */
class CalendarCommitmentReconciliation
{
    public function __construct(private CalendarCommitmentEvidence $evidence, private ConfirmedVersionLookup $lookup) {}

    public function plan(object $r,stdClass $draft,array $changedDates,array $holidays): ?array
    {
        $today=now('Asia/Kuala_Lumpur')->toDateString();
        $year=(int)substr($today,0,4)+1;
        if($r->status!=='APPROVED'||$r->leave_type!=='AL'||$r->attendance_review_required
            || (int)$r->requester_user_id===(int)auth()->id()
            || !in_array($r->session_mode,['FULL','AM','PM'],true)
            || DB::table('leave_request_partial_cancellations')->where('request_id',$r->id)->whereIn('status',['REQUESTED','HR_VERIFIED','CONFIRMED'])->exists()
            || ExitPositiveSettlementService::hasLivePayment((int)$r->employee_id)
            || DB::table('leave_exit_settlements')->where('employee_id',$r->employee_id)->exists()) {
            throw new DomainException('Komitmen mempunyai kes bersaing atau sejarah refund yang memerlukan semakan HR.');
        }
        $reservation=DB::table('leave_reservations')->where('id',$r->reservation_id)->first();
        $commitment=DB::table('leave_annual_commitments')->where('reservation_id',$r->reservation_id)->first();
        if($reservation===null||$reservation->status!=='COMMITTED'||(int)$reservation->employee_id!==(int)$r->employee_id
            ||$reservation->request_key!==$r->request_key||(int)$reservation->revision!==(int)$r->revision
            ||(int)$reservation->tabung_units!==0||(int)$reservation->annual_units!==(int)$reservation->requested_units
            ||$commitment===null||$commitment->status!=='COMMITTED'||$commitment->settled_ledger_entry_id!==null||$commitment->cancel_operation_id!==null) {
            throw new DomainException('Komitmen asal belum dapat disahkan.');
        }
        $account=DB::table('leave_annual_accounts')->where('id',$commitment->annual_account_id)->first();
        $confirmation=DB::table('leave_annual_entitlement_confirmations')->where('annual_account_id',$commitment->annual_account_id)->first();
        $event=DB::table('leave_reservation_events')->where('reservation_id',$reservation->id)->where('event_code','COMMITTED')->first();
        $approval=DB::table('leave_balance_operations')->where('id',$commitment->approval_operation_id)->first();
        if($account===null||(int)$account->employee_id!==(int)$r->employee_id||(int)$account->leave_year!==$year
            ||$confirmation===null||(int)$confirmation->confirmed_half_day_units<(int)$commitment->units
            ||$event===null||(int)$event->balance_operation_id!==(int)$commitment->approval_operation_id
            ||$approval===null||$approval->operation_type!=='COMMIT'||(int)$approval->employee_id!==(int)$r->employee_id
            ||(int)$approval->actor_id!==(int)$commitment->approved_by
            ||DB::table('leave_ledger_entries')->where('annual_account_id',$account->id)->exists()
            ||DB::table('leave_annual_year_closes')->where('annual_account_id',$account->id)->exists()) {
            throw new DomainException('Akaun tahun hadapan mesti belum dikreditkan dan komitmen belum diposting.');
        }
        $prior=$this->evidence->inspect($commitment);
        $slots=DB::table('leave_active_slots as s')->join('leave_reservation_slot_allocations as a',fn($j)=>$j
            ->on('a.reservation_id','=','s.reservation_id')->on('a.leave_date','=','s.leave_date')->on('a.session_code','=','s.session_code'))
            ->join('leave_request_days as d',fn($j)=>$j->on('d.leave_date','=','s.leave_date')->on('d.session_code','=','s.session_code')->where('d.revision_id',$r->revision_id))
            ->join('leave_annual_accounts as annual','annual.id','=','a.annual_account_id')
            ->where('s.reservation_id',$reservation->id)->orderBy('s.leave_date')->orderBy('s.session_code')
            ->get(['s.id as slot_id','s.employee_id','s.leave_date','s.session_code','s.status','a.id as allocation_id',
                'a.allocation_bucket','a.annual_account_id','a.tabung_account_id','a.source_year','a.units','a.leave_year',
                'annual.employee_id as account_employee','annual.leave_year as account_year']);
        if($slots->count()!==(int)$reservation->requested_units
            ||$slots->count()!==DB::table('leave_active_slots')->where('reservation_id',$reservation->id)->count()
            ||$slots->count()!==DB::table('leave_request_days')->where('revision_id',$r->revision_id)->count()
            ||$slots->count()!==DB::table('leave_reservation_slot_allocations')->where('reservation_id',$reservation->id)->count())throw new DomainException('Pemetaan semua sesi asal diperlukan.');
        $priorRefunds=DB::table('leave_calendar_approved_refund_slots as f')
            ->join('leave_calendar_approved_refunds as c','c.id','=','f.refund_id')
            ->join('leave_ledger_entries as e','e.id','=','f.refund_entry_id')
            ->where('c.reservation_id',$reservation->id)->orderBy('f.id')
            ->get(['f.slot_id','f.allocation_id','f.refund_id','f.refund_entry_id','c.request_id','c.revision_id',
                'c.balance_operation_id as refund_operation','c.annual_units','c.tabung_units','c.burn_units',
                'e.annual_account_id','e.tabung_account_id','e.source_year','e.kind','e.signed_half_day_units',
                'e.reverses_entry_id','e.balance_operation_id']);
        if($priorRefunds->keyBy('slot_id')->count()!==$priorRefunds->count()
            ||$priorRefunds->keyBy('allocation_id')->count()!==$priorRefunds->count())throw new DomainException('Bukti refund terdahulu tidak unik.');
        $priorBySlot=$priorRefunds->keyBy('slot_id');
        $effective=[];$groups=[];$oldCommitment=0;$seenRefunds=[];$priorByDebit=[];$priorByCase=[];
        foreach($slots as $s){
            if((int)$s->units!==1||(int)$s->employee_id!==(int)$r->employee_id||(int)$s->account_employee!==(int)$r->employee_id
                ||$s->allocation_bucket!=='ANNUAL'||$s->tabung_account_id!==null||$s->source_year!==null
                ||(int)$s->account_year!==(int)$s->leave_year||(int)$s->leave_year!==(int)substr($s->leave_date,0,4)
                ||$s->leave_date<$r->starts_on||$s->leave_date>$r->ends_on)throw new DomainException('Sumber AL asal tidak sepadan.');
            $id=(int)$s->annual_account_id;
            $groups[$id]=($groups[$id]??0)+1;
            if($id===(int)$account->id)$oldCommitment++;
            if(in_array((int)$s->slot_id,$prior['slot_ids'],true)){
                if($s->status!=='RELEASED'||$id!==(int)$account->id)throw new DomainException('Sesi pengurangan terdahulu tidak sepadan.');
                continue;
            }
            $f=$priorBySlot->get($s->slot_id);
            if($f!==null){
                if($s->status!=='RELEASED'||$id===(int)$account->id||(int)$f->allocation_id!==(int)$s->allocation_id
                    ||(int)$f->request_id!==(int)$r->id||(int)$f->revision_id!==(int)$r->revision_id
                    ||(int)$f->refund_operation!==(int)$f->balance_operation_id
                    ||$f->kind!=='approved_leave_calendar_refund'||$f->reverses_entry_id===null
                    ||(int)$f->annual_account_id!==$id||$f->tabung_account_id!==null||$f->source_year!==null
                    ||(int)$f->tabung_units!==0||(int)$f->burn_units!==0||(int)$f->signed_half_day_units<1)throw new DomainException('Bukti debit terdahulu tidak sepadan.');
                $seenRefunds[]=(int)$s->slot_id;
                $priorByDebit[(int)$f->reverses_entry_id][(int)$f->refund_entry_id]=($priorByDebit[(int)$f->reverses_entry_id][(int)$f->refund_entry_id]??0)+1;
                $priorByCase[(int)$f->refund_id]=($priorByCase[(int)$f->refund_id]??0)+1;
                continue;
            }
            if($s->status!=='COMMITTED')throw new DomainException('Sesi telah diubah oleh proses lain.');
            $effective[$s->leave_date.':'.$s->session_code]=['slot_id'=>(int)$s->slot_id,'allocation_id'=>(int)$s->allocation_id,
                'date'=>$s->leave_date,'session'=>$s->session_code,'annual_id'=>$id];
        }
        if($oldCommitment!==(int)$commitment->units)throw new DomainException('Jumlah komitmen asal tidak sepadan.');
        if(count($seenRefunds)!==$priorRefunds->count())throw new DomainException('Bukti refund mempunyai sesi yang tidak dikenali.');
        foreach(DB::table('leave_calendar_approved_refunds')->where('reservation_id',$reservation->id)->get() as $case){
            if((int)$case->annual_units!==($priorByCase[$case->id]??0)||(int)$case->annual_units<1||(int)$case->tabung_units!==0||(int)$case->burn_units!==0)throw new DomainException('Jumlah refund terdahulu tidak sepadan.');
        }
        unset($groups[(int)$account->id]);
        if(count($groups)>1)throw new DomainException('Lebih daripada satu akaun debit memerlukan semakan berasingan.');
        $postedAccountId=null;$postedDebitId=null;
        $posted=DB::table('leave_ledger_entries')->where('balance_operation_id',$approval->id)->where('kind','approved_leave_use')->get();
        if($posted->count()!==count($groups))throw new DomainException('Debit sumber tahun lain tidak sepadan.');
        foreach($groups as $id=>$units){
            $matches=$posted->where('annual_account_id',$id);$entry=$matches->first();
            if($matches->count()!==1||(int)$entry->signed_half_day_units!==-$units||$entry->tabung_account_id!==null
                ||$entry->source_year!==null||$entry->reverses_entry_id!==null)throw new DomainException('Debit sumber tahun lain tidak sepadan.');
            $other=DB::table('leave_annual_accounts')->where('id',$id)->first();
            if($other===null||(int)$other->leave_year!==$year-1||(int)$other->employee_id!==(int)$r->employee_id
                ||DB::table('leave_annual_year_closes')->where('annual_account_id',$id)->exists())throw new DomainException('Debit bukan akaun terbuka tahun semasa.');
            $expected=$priorByDebit[(int)$entry->id]??[];
            $reversals=DB::table('leave_ledger_entries')->where('reverses_entry_id',$entry->id)->get();
            if($reversals->count()!==count($expected))throw new DomainException('Debit mempunyai reversal luar skop.');
            foreach($reversals as $reversal){
                if($reversal->kind!=='approved_leave_calendar_refund'||(int)$reversal->signed_half_day_units!==($expected[(int)$reversal->id]??0)
                    ||(int)$reversal->annual_account_id!==$id||$reversal->tabung_account_id!==null||$reversal->source_year!==null)throw new DomainException('Reversal terdahulu tidak sepadan.');
            }
            if(array_sum($expected)>$units)throw new DomainException('Refund melebihi debit asal.');
            $postedAccountId=(int)$id;$postedDebitId=(int)$entry->id;
            unset($priorByDebit[(int)$entry->id]);
        }
        if($priorByDebit!==[])throw new DomainException('Bukti reversal tidak berpaut kepada debit asal.');
        $new=[];
        try{
            $end=new DateTimeImmutable($r->ends_on);
            for($date=new DateTimeImmutable($r->starts_on);$date<=$end;$date=$date->modify('+1 day')){
                $value=$date->format('Y-m-d');$schedule=$this->lookup->workingScheduleFor($value);
                $dayHolidays=$value>=$draft->effective_from&&$value<=$draft->effective_to?$holidays:$this->lookup->calendarFor($value)['holidays'];
                if(in_array($value,$dayHolidays,true)||!in_array((int)$date->format('N'),$schedule->working_weekdays,true))continue;
                foreach($r->session_mode==='FULL'?['AM','PM']:[$r->session_mode] as $session)$new[$value.':'.$session]=true;
            }
        }catch(\RuntimeException $e){throw new DomainException('Liputan kalendar atau jadual tidak lengkap.',previous:$e);}
        if(array_diff_key($new,$effective)!==[])throw new DomainException('Pindaan menambah sesi; tiada tambahan komitmen automatik.');
        $removed=array_values(array_diff_key($effective,$new));
        if($removed===[])return null;
        $commitmentSlots=[];$postedSlots=[];
        foreach($removed as $slot){
            if($slot['date']<=$today||!in_array($slot['date'],$changedDates,true)||!in_array($slot['date'],$holidays,true))throw new DomainException('Sesi bukan cuti baharu atau telah bermula; semakan HR diperlukan.');
            if($slot['annual_id']===(int)$account->id)$commitmentSlots[]=$slot;
            elseif($postedAccountId!==null&&$slot['annual_id']===$postedAccountId)$postedSlots[]=$slot;
            else throw new DomainException('Sumber sesi tidak dapat disahkan.');
        }
        $before=(int)$commitment->units-$prior['units'];$after=$before-count($commitmentSlots);
        if($after<0)throw new DomainException('Pengurangan melebihi komitmen efektif.');
        return ['request'=>(array)$r,'commitment_id'=>(int)$commitment->id,'annual_id'=>(int)$account->id,'year'=>$year,
            'before_units'=>$before,'after_units'=>$after,'reduced_units'=>count($commitmentSlots),'slots'=>$commitmentSlots,
            'posted_slots'=>$postedSlots,'posted_units'=>count($postedSlots),'posted_account_id'=>$postedAccountId,'posted_debit_id'=>$postedDebitId,
            'affected_dates'=>array_values(array_unique(array_column($commitmentSlots,'date'))),'prior'=>$prior,
            'effective_before'=>count($effective),'effective_after'=>count($new)];
    }

    /** Separate reversal operation; the enclosing calendar transaction is atomic with commitment release. */
    private function applyPosted(stdClass $draft,int $actor,array $plan): void
    {
        $r=$plan['request'];$units=$plan['posted_units'];
        $key='calendar-approved:'.$draft->id.':'.$r['revision_id'];
        $op=DB::table('leave_balance_operations')->insertGetId(['employee_id'=>$r['employee_id'],'actor_id'=>$actor,'operation_key'=>$key,
            'operation_type'=>'CALENDAR_REFUND','payload_hash'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR)),'created_at'=>now()]);
        $case=DB::table('leave_calendar_approved_refunds')->insertGetId(['calendar_version_id'=>$draft->id,'request_id'=>$r['id'],
            'revision_id'=>$r['revision_id'],'reservation_id'=>$r['reservation_id'],'actor_id'=>$actor,'balance_operation_id'=>$op,
            'annual_units'=>$units,'tabung_units'=>0,'burn_units'=>0,'created_at'=>now()]);
        $entry=DB::table('leave_ledger_entries')->insertGetId(['annual_account_id'=>$plan['posted_account_id'],'balance_operation_id'=>$op,
            'actor_id'=>$actor,'kind'=>'approved_leave_calendar_refund','signed_half_day_units'=>$units,
            'operation_key'=>$key.':AL','reverses_entry_id'=>$plan['posted_debit_id'],'source_year'=>null]);
        foreach($plan['posted_slots'] as $s)DB::table('leave_calendar_approved_refund_slots')->insert(['refund_id'=>$case,'slot_id'=>$s['slot_id'],
            'allocation_id'=>$s['allocation_id'],'refund_entry_id'=>$entry,'created_at'=>now()]);
        $count=DB::table('leave_active_slots')->where('reservation_id',$r['reservation_id'])->where('status','COMMITTED')
            ->whereIn('id',array_column($plan['posted_slots'],'slot_id'))->update(['status'=>'RELEASED','active_slot_key'=>null,'resolved_at'=>now()]);
        if($count!==$units)throw new DomainException('Sesi debit diposting berubah.');
        DB::table('leave_calendar_approved_notices')->insert(['refund_id'=>$case,'recipient_id'=>$r['requester_user_id'],'event'=>'CALENDAR_APPROVED_REFUND',
            'request_reference'=>$r['request_key'],'message'=>'Cuti kekal diluluskan. Refund AL sumber asal '.($units/2).' hari. Komitmen belum diposting dikira berasingan.','created_at'=>now()]);
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$actor,'action_code'=>'leave.calendar.approved_refunded','target_ref'=>'leave_request:'.$r['id'],
            'outcome'=>'SUCCESS','metadata'=>['source'=>'calendar_reconciliation','correlation_id'=>$key]]);
    }

    public function apply(stdClass $draft,int $actor,array $changedDates,array $plans): void
    {
        if(DB::transactionLevel()<1||(int)auth()->id()!==$actor)throw new DomainException('Transaksi pengaktifan HR diperlukan.');
        $holidays=DB::table('leave_calendar_days')->where('calendar_version_id',$draft->id)->whereNull('cancelled_at')->whereNull('cancelled_by')->pluck('date')->all();
        $sup=DB::table('leave_calendar_supersessions')->where('replacement_version_id',$draft->id)->where('activated_by',$actor)->first();
        if($sup===null)throw new DomainException('Pindaan belum disahkan.');
        foreach($plans as $plan){
            $r=$plan['request'];
            $employee=DB::table('employees')->where('id',$r['employee_id'])->lockForUpdate()->first();
            $request=DB::table('leave_requests')->where('id',$r['id'])->lockForUpdate()->first();
            $accountIds=array_values(array_unique(array_filter([$plan['annual_id'],$plan['posted_account_id']])));
            sort($accountIds,SORT_NUMERIC);
            DB::table('leave_annual_accounts')->whereIn('id',$accountIds)->orderBy('id')->lockForUpdate()->get();
            DB::table('leave_reservations')->where('id',$r['reservation_id'])->lockForUpdate()->first();
            DB::table('leave_annual_commitments')->where('id',$plan['commitment_id'])->lockForUpdate()->first();
            if($employee===null||$request===null||$request->status!=='APPROVED'||(int)$request->current_revision!==(int)$r['revision']
                ||$request->attendance_review_required||$this->plan((object)$r,$draft,$changedDates,$holidays)!==$plan)throw new DomainException('Komitmen berubah. Refresh preview.');
            if($plan['posted_units']>0){
                $this->applyPosted($draft,$actor,$plan);
            }
            if($plan['reduced_units']===0)continue;
            $key='calendar-commitment:'.$draft->id.':'.$r['revision_id'];
            $op=DB::table('leave_balance_operations')->insertGetId(['employee_id'=>$employee->id,'actor_id'=>$actor,'operation_key'=>$key,
                'operation_type'=>'CALENDAR_COMMITMENT','payload_hash'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR)),'created_at'=>now()]);
            $id=DB::table('leave_calendar_commitment_reductions')->insertGetId(['calendar_version_id'=>$draft->id,'request_id'=>$r['id'],
                'revision_id'=>$r['revision_id'],'reservation_id'=>$r['reservation_id'],'commitment_id'=>$plan['commitment_id'],
                'balance_operation_id'=>$op,'actor_id'=>$actor,'before_units'=>$plan['before_units'],'reduced_units'=>$plan['reduced_units'],'after_units'=>$plan['after_units'],'created_at'=>now()]);
            foreach($plan['slots'] as $s)DB::table('leave_calendar_commitment_reduction_slots')->insert(['reduction_id'=>$id,'slot_id'=>$s['slot_id'],'allocation_id'=>$s['allocation_id'],'created_at'=>now()]);
            $count=DB::table('leave_active_slots')->where('reservation_id',$r['reservation_id'])->where('status','COMMITTED')
                ->whereIn('id',array_column($plan['slots'],'slot_id'))->update(['status'=>'RELEASED','active_slot_key'=>null,'resolved_at'=>now()]);
            if($count!==$plan['reduced_units'])throw new DomainException('Sesi komitmen berubah.');
            if($plan['after_units']===0){
                $updated=DB::table('leave_annual_commitments')->where('id',$plan['commitment_id'])->where('status','COMMITTED')
                    ->update(['status'=>'CANCELLED','cancel_operation_id'=>$op,'resolved_at'=>now()]);
                if($updated!==1)throw new DomainException('Komitmen sifar tidak dibatalkan.');
            }
            $snapshot=app(CalendarReviewReconciliation::class)->plan((object)$r,$plan['affected_dates'],$holidays,'COMMITMENT_REDUCED',
                'Komitmen tahun hadapan dikurangkan tanpa refund ledger.');
            $snapshot['before_units']=$plan['reduced_units'];$snapshot['proposed_units']=0;
            $case=DB::table('leave_calendar_review_cases')->insertGetId(['calendar_version_id'=>$draft->id,'request_id'=>$r['id'],
                'revision_id'=>$r['revision_id'],'actor_id'=>$actor,'kind'=>'COMMITMENT_REDUCED','reason'=>$snapshot['reason'],
                'before_units'=>$snapshot['before_units'],'proposed_units'=>0,'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            $message='Komitmen AL '.$plan['year'].' dikurangkan daripada '.($plan['before_units']/2).' kepada '.($plan['after_units']/2).' hari. Tiada refund ledger; hanya komitmen efektif diposting semasa kredit tahunan. Kelulusan asal dikekalkan.';
            DB::table('leave_calendar_review_actions')->insert(['case_id'=>$case,'actor_id'=>$actor,'action'=>'RESOLVE_COMMITMENT',
                'reference'=>$sup->reference,'note'=>$message,'operation_key'=>Str::uuid()->toString(),
                'observed_request_status'=>'APPROVED','observed_revision'=>$r['revision'],'created_at'=>now()]);
            DB::table('leave_calendar_review_notices')->insert(['case_id'=>$case,'recipient_id'=>$r['requester_user_id'],'event'=>'CALENDAR_COMMITMENT_REDUCED',
                'request_reference'=>$r['request_key'],'message'=>$message,'created_at'=>now()]);
            AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$actor,'action_code'=>'leave.calendar.commitment_reduced','target_ref'=>'leave_request:'.$r['id'],
                'outcome'=>'SUCCESS','metadata'=>['source'=>'calendar_reconciliation','correlation_id'=>$key]]);
        }
    }
}
