<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Explicit HR-confirmed decrease of posted original sessions only. */
class CalendarUsageRefundService
{
    public function __construct(private LedgerPostedTotals $totals, private ConfirmedVersionLookup $lookup) {}

    public function token(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
    }

    public function plan(object $case, array $snapshot, object $request, bool $lock = false): array
    {
        $caseId = (int) $case->id;
        $version = (int) $case->calendar_version_id;
        $requestId = (int) ($request->request_id ?? $request->id);
        $status = $request->current_status ?? $request->status;
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $year = (int) substr($today, 0, 4);
        if (! in_array($case->kind, ['APPROVED_REVIEW','EL_REVIEW','CANCELLATION_PENDING'], true)
            || $status !== 'APPROVED' || (int) $request->current_revision !== (int) $snapshot['revision']
            || $request->attendance_review_required || (int) $snapshot['request_id'] !== $requestId
            || $snapshot['added_dates'] === [] || array_diff($snapshot['affected_dates'], $snapshot['added_dates']) !== []) {
            throw new DomainException('Refund penggunaan terhad kepada kes penurunan sesi yang kekal diluluskan, tanpa semakan lain atau penambahan sesi.');
        }
        if (DB::table('leave_calendar_supersessions')->where('source_version_id', $version)->exists()
            || ! DB::table('leave_calendar_supersessions')->where('replacement_version_id', $version)->exists()
            || DB::table('leave_calendar_review_cases as c')->where('c.request_id', $requestId)->where('c.id', '!=', $caseId)
                ->where('c.kind', '!=', 'DRAFT_RECALC')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('leave_calendar_review_actions as a')
                    ->whereColumn('a.case_id','c.id')->whereIn('a.action',['CLOSE_TERMINAL','RETAIN_ORIGINAL','RESOLVE_USAGE','RESOLVE_COMMITMENT']))->exists()
            || DB::table('leave_request_partial_cancellations')->where('request_id',$requestId)->whereIn('status',['REQUESTED','HR_VERIFIED','CONFIRMED'])->exists()
            || ExitPositiveSettlementService::hasLivePayment((int) $snapshot['employee_id'])
            || DB::table('leave_exit_settlements')->where('employee_id',$snapshot['employee_id'])->exists()) {
            throw new DomainException('Versi atau kes bersaing, pembatalan atau penyelesaian keluar memerlukan semakan berasingan.');
        }
        $reservation = DB::table('leave_reservations')->where('id',$snapshot['reservation_id'])->first();
        if ($reservation === null || $reservation->status !== 'COMMITTED' || (int) $reservation->employee_id !== (int) $snapshot['employee_id']
            || $reservation->request_key !== $snapshot['request_key'] || (int) $reservation->revision !== (int) $snapshot['revision']) {
            throw new DomainException('Reservation asal tidak sepadan.');
        }
        $commitment = DB::table('leave_annual_commitments')->where('reservation_id',$reservation->id)->first();
        if ($commitment !== null && !in_array($commitment->status,['SETTLED','CANCELLED'],true)) throw new DomainException('Komitmen belum diposting perlu diselesaikan dahulu.');
        $annualIds = DB::table('leave_reservation_slot_allocations')->where('reservation_id',$reservation->id)
            ->whereNotNull('annual_account_id')->distinct()->pluck('annual_account_id')->all();
        $annualIds = array_values(array_unique(array_map('intval',[...$annualIds, (int) $reservation->annual_account_id])));
        $accountQuery = DB::table('leave_annual_accounts')->whereIn('id',$annualIds)->orderBy('id');
        $tabungQuery = DB::table('leave_tabung_accounts')->where('id',$reservation->tabung_account_id);
        if ($lock) { $accountQuery->lockForUpdate(); $tabungQuery->lockForUpdate(); }
        $accounts = $accountQuery->get()->keyBy('id');
        $tabung = $tabungQuery->first();
        if ($accounts->count() !== count($annualIds) || $accounts->contains(fn ($a) => (int) $a->employee_id !== (int) $reservation->employee_id)
            || $tabung === null || (int) $tabung->employee_id !== (int) $reservation->employee_id) {
            throw new DomainException('Akaun sumber tidak lengkap.');
        }
        if ($lock) DB::table('leave_reservations')->where('id',$reservation->id)->lockForUpdate()->first();
        $slots = DB::table('leave_active_slots as s')->join('leave_reservation_slot_allocations as a',fn($j) => $j
            ->on('a.reservation_id','=','s.reservation_id')->on('a.leave_date','=','s.leave_date')->on('a.session_code','=','s.session_code'))
            ->join('leave_request_days as d',fn($j) => $j->on('d.leave_date','=','s.leave_date')->on('d.session_code','=','s.session_code')->where('d.revision_id',$snapshot['revision_id']))
            ->where('s.reservation_id',$reservation->id)->orderBy('s.id')
            ->get(['s.id as slot_id','s.employee_id','s.status','s.leave_date','s.session_code','a.id as allocation_id','a.allocation_bucket',
                'a.annual_account_id','a.tabung_account_id','a.source_year','a.leave_year','a.units']);
        if ($slots->count() !== (int) $reservation->requested_units
            || $slots->count() !== DB::table('leave_reservation_slot_allocations')->where('reservation_id',$reservation->id)->count()
            || $slots->count() !== DB::table('leave_active_slots')->where('reservation_id',$reservation->id)->count()
            || $slots->count() !== DB::table('leave_request_days')->where('revision_id',$snapshot['revision_id'])->count()) {
            throw new DomainException('Pemetaan semua sesi asal tidak lengkap.');
        }
        $allocations=DB::table('leave_reservation_slot_allocations')->where('reservation_id',$reservation->id)
            ->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get();
        $prior=app(LeaveBalanceTransactionService::class)->verifiedCalendarCancellationEvidence(
            $reservation,(object)['request_id'=>$requestId,'revision'=>$snapshot['revision']],$allocations,forUsage:true,lock:$lock);
        foreach($slots as $slot){
            $released=in_array((int)$slot->allocation_id,$prior['allocation_ids'],true);
            if($slot->status!==($released?'RELEASED':'COMMITTED'))throw new DomainException('Sesi telah berubah tanpa bukti refund atau pengurangan komitmen yang sah.');
        }
        $action = DB::table('leave_calendar_review_actions')->where('case_id',$caseId)->where('action','VERIFY_USAGE')->orderByDesc('id')->first();
        if ($action === null || (int) $action->observed_revision !== (int) $snapshot['revision']) throw new DomainException('Rekod pengesahan penggunaan sebenar dahulu.');
        $findings = DB::table('leave_calendar_usage_findings')->where('action_id',$action->id)->orderBy('slot_id')->get()->keyBy('slot_id');
        // A later review may include previously released sessions in its immutable snapshot.
        // They are historical evidence, not candidates for a second refund.
        $snapshotActive=collect($snapshot['slots'])->where('status','COMMITTED')->keyBy('id');
        $affected = $slots->filter(fn ($s) => $s->status==='COMMITTED' && in_array($s->leave_date,$snapshot['added_dates'],true))->values();
        if ($affected->isEmpty() || $affected->count() !== $findings->count()
            || $affected->count() !== $snapshotActive->count()
            || $affected->contains(fn ($s) => $s->leave_date >= $today || !$snapshotActive->has($s->slot_id))) {
            throw new DomainException('Semua sesi terjejas mesti telah berlalu dan mempunyai dapatan HR terkini.');
        }
        $groups = []; $refunds = []; $used = 0;
        foreach ($slots as $s) {
            $annual = $s->allocation_bucket === 'ANNUAL';
            $account = $annual ? $accounts->get($s->annual_account_id) : null;
            if ((int) $s->units !== 1 || (int) $s->employee_id !== (int) $reservation->employee_id
                || (int) substr($s->leave_date,0,4) !== (int) $s->leave_year
                || ($annual ? ($account === null || (int) $account->leave_year !== (int) $s->leave_year || $s->source_year !== null || $s->tabung_account_id !== null)
                    : ($s->allocation_bucket !== 'TABUNG' || (int) $s->tabung_account_id !== (int) $tabung->id || $s->annual_account_id !== null || $s->source_year === null))) {
                throw new DomainException('Sumber sesi asal tidak sepadan.');
            }
            $key = $annual ? 'A:'.$s->annual_account_id : 'T:'.$s->source_year;
            $groups[$key] = ($groups[$key] ?? 0) + 1;
            if ($s->status!=='COMMITTED' || !in_array($s->leave_date,$snapshot['added_dates'],true)) continue;
            $f = $findings->get($s->slot_id);
            try {
                $cal = $this->lookup->calendarFor($s->leave_date);
            } catch (\Illuminate\Database\QueryException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                throw new DomainException('Liputan kalendar aktif belum dapat disahkan.', previous: $e);
            }
            if ($f === null || (int) $f->allocation_id !== (int) $s->allocation_id || $f->leave_date !== $s->leave_date
                || $f->session_code !== $s->session_code || ! in_array($f->finding,['USED','NOT_USED'],true)
                || (int) $cal['version']->id !== $version || ! in_array($s->leave_date,$cal['holidays'],true)) {
                throw new DomainException('Dapatan belum lengkap atau sesi tidak lagi terjejas oleh kalendar aktif.');
            }
            if ($f->finding === 'USED') { $used++; continue; }
            $refunds[] = ['slot_id'=>(int)$s->slot_id,'allocation_id'=>(int)$s->allocation_id,'group'=>$key,'finding_id'=>(int)$f->id];
        }
        $event = DB::table('leave_reservation_events')->where('reservation_id',$reservation->id)->where('event_code','COMMITTED')->first();
        if ($event === null) throw new DomainException('Debit asal tidak ditemui.');
        if (array_sum(array_filter($groups,fn($k)=>str_starts_with($k,'A:'),ARRAY_FILTER_USE_KEY)) !== (int)$reservation->annual_units
            || array_sum($groups) !== (int)$reservation->requested_units
            || array_sum($groups) !== (int)$reservation->annual_units + (int)$reservation->tabung_units) {
            throw new DomainException('Jumlah sumber asal tidak sepadan.');
        }
        if($commitment!==null){
            $id=(int)$commitment->annual_account_id;$key='A:'.$id;
            $removed=$prior['unposted_annual'][$id]??0;$net=(int)$commitment->units-$removed;
            if(($groups[$key]??0)!==(int)$commitment->units||$net<0
                ||(int)$commitment->approval_operation_id!==(int)$event->balance_operation_id)throw new DomainException('Komitmen asal tidak sepadan.');
            if($commitment->status==='SETTLED'&&$net>0
                && DB::table('leave_ledger_entries')->where('id',$commitment->settled_ledger_entry_id)
                    ->where('annual_account_id',$id)->where('balance_operation_id',$event->balance_operation_id)
                    ->where('kind','approved_leave_use')->where('signed_half_day_units',-$net)->exists()){
                $groups[$key]=$net;
            }elseif($commitment->status==='CANCELLED'&&$net===0&&$removed>0){
                unset($groups[$key]);
            }else throw new DomainException('Debit komitmen efektif tidak dapat disahkan.');
        }
        $entries = DB::table('leave_ledger_entries')->where('balance_operation_id',$event->balance_operation_id)->where('kind','approved_leave_use')->orderBy('id')->get();
        if ($entries->count() !== count($groups)) throw new DomainException('Debit asal tidak lengkap.');
        $amounts = []; $debits = []; $annualUnits = 0; $tabungUnits = 0;
        $priorDebits=$prior['debits'];
        foreach ($groups as $key=>$units) {
            $annual = str_starts_with($key,'A:'); $id=(int)substr($key,2);
            $matches=$entries->filter(fn($e)=>$annual?((int)$e->annual_account_id===$id&&$e->tabung_account_id===null&&$e->source_year===null)
                :((int)$e->tabung_account_id===(int)$tabung->id&&$e->annual_account_id===null&&(int)$e->source_year===$id));
            $debit=$matches->first();
            if($matches->count()!==1 || (int)$debit->signed_half_day_units!==-$units || $debit->reverses_entry_id!==null) throw new DomainException('Debit asal tidak sepadan.');
            $expected=$priorDebits[(int)$debit->id]??[];
            $reversals=DB::table('leave_ledger_entries')->where('reverses_entry_id',$debit->id)->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get();
            if($reversals->count()!==count($expected) || $reversals->contains(fn($e)=>
                $e->kind!=='approved_leave_calendar_refund'||(int)$e->signed_half_day_units!==($expected[(int)$e->id]??0)
                ||$e->annual_account_id!=$debit->annual_account_id||$e->tabung_account_id!=$debit->tabung_account_id||$e->source_year!=$debit->source_year))
                throw new DomainException('Reversal terdahulu tidak mempunyai bukti sesi sepadan.');
            unset($priorDebits[(int)$debit->id]);
            $debits[$key]=(int)$debit->id;
            $amount=count(array_filter($refunds,fn($s)=>$s['group']===$key));
            if(array_sum($expected)+$amount>$units)throw new DomainException('Refund baharu melebihi baki debit asal.');
            if($amount===0)continue;
            $amounts[$key]=$amount;
            if($annual)$annualUnits+=$amount;else $tabungUnits+=$amount;
        }
        if($priorDebits!==[] || $annualUnits+$tabungUnits!==count($refunds))throw new DomainException('Bukti reversal atau sumber refund tidak sepadan dengan debit asal.');
        $tabungBefore=(int)DB::table('leave_ledger_entries')->where('tabung_account_id',$tabung->id)->sum('signed_half_day_units');
        $historical=[];$tabungBurn=0;$cap=null;
        foreach($amounts as $key=>$units) {
            if(!str_starts_with($key,'A:'))continue;
            $account=$accounts->get((int)substr($key,2));
            if((int)$account->leave_year>$year)throw new DomainException('Sumber tahun hadapan belum boleh dipulangkan.');
            $closed=DB::table('leave_annual_year_closes')->where('annual_account_id',$account->id)->first();
            if((int)$account->leave_year===$year && $closed!==null)throw new DomainException('Akaun tahun semasa ditutup.');
            if((int)$account->leave_year<$year){
                $posted=$this->totals->forAccounts((int)$account->id,(int)$tabung->id);
                $pending=$this->totals->pendingAnnualUnits((int)$account->id);
                if($closed===null || (int)$closed->employee_id!==(int)$reservation->employee_id || (int)$closed->tabung_account_id!==(int)$tabung->id
                    || $posted['annual_half_day_units']<$pending)throw new DomainException('Tahun asal belum ditutup atau mempunyai defisit. Selesaikan dahulu.');
                $historical[(int)$account->id]=['year'=>(int)$account->leave_year,'units'=>$units,'annual_before'=>$posted['annual_half_day_units'],'pending'=>$pending];
            }
        }
        if($tabungUnits>0 || $historical!==[]){
            $rate=(new TabungCapacity)->confirmedRateFor((int)$reservation->employee_id,$year);
            if($rate===null || $tabungBefore<0 || $tabungBefore>(int)$rate->annual_rate_units)throw new DomainException('Sahkan had Tabung semasa.');
            $cap=(int)$rate->annual_rate_units;
            $this->totals->allocateTabungFifo((int)$tabung->id,0);
            $tabungBurn=max(0,$tabungBefore+$tabungUnits-$cap);
            $running=$tabungBefore+$tabungUnits-$tabungBurn;
            uasort($historical,fn($a,$b)=>$a['year']<=>$b['year']);
            foreach($historical as &$h){$h['transfer']=min($h['units'],$cap-$running);$h['burn']=$h['units']-$h['transfer'];$running+=$h['transfer'];}
            unset($h);
        }
        return ['case_id'=>$caseId,'version'=>$version,'revision_id'=>(int)$snapshot['revision_id'],'reservation_id'=>(int)$reservation->id,
            'employee_id'=>(int)$reservation->employee_id,'tabung_id'=>(int)$tabung->id,'verification_id'=>(int)$action->id,
            'refunds'=>$refunds,'amounts'=>$amounts,'debits'=>$debits,'prior_proof'=>$prior,'annual_units'=>$annualUnits,'tabung_units'=>$tabungUnits,
            'used_units'=>$used,'tabung_before'=>$tabungBefore,'tabung_burn'=>$tabungBurn,'cap'=>$cap,'historical'=>$historical];
    }

    public function post(object $case,object $request,int $actor,int $actionId,array $plan): void
    {
        if(!app()->environment(['local','testing']) || DB::transactionLevel()<1 || (int)auth()->id()!==$actor
            || (int)$request->requester_user_id===$actor) throw new DomainException('Transaksi HR diperlukan.');
        $token=$this->token($plan);
        $refundId=null;
        if($plan['refunds']!==[]){
            $key='calendar-usage:'.$case->id;
            $op=DB::table('leave_balance_operations')->insertGetId(['employee_id'=>$plan['employee_id'],'actor_id'=>$actor,'operation_key'=>$key,
                'operation_type'=>'CALENDAR_REFUND','payload_hash'=>$token,'created_at'=>now()]);
            $refundId=DB::table('leave_calendar_approved_refunds')->insertGetId(['calendar_version_id'=>$plan['version'],'request_id'=>$request->id,
                'revision_id'=>$plan['revision_id'],'reservation_id'=>$plan['reservation_id'],'actor_id'=>$actor,'balance_operation_id'=>$op,
                'annual_units'=>$plan['annual_units'],'tabung_units'=>$plan['tabung_units'],'burn_units'=>$plan['tabung_burn'],'created_at'=>now()]);
            DB::table('leave_calendar_usage_resolutions')->insert(['case_id'=>$case->id,'action_id'=>$actionId,'verification_action_id'=>$plan['verification_id'],
                'refund_id'=>$refundId,'preview_token'=>$token,'snapshot'=>json_encode($plan,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            $credits=[];
            foreach($plan['amounts'] as $bucket=>$units){
                $annual=str_starts_with($bucket,'A:');$source=(int)substr($bucket,2);
                $credits[$bucket]=DB::table('leave_ledger_entries')->insertGetId(['annual_account_id'=>$annual?$source:null,
                    'tabung_account_id'=>$annual?null:$plan['tabung_id'],'source_year'=>$annual?null:$source,'actor_id'=>$actor,
                    'balance_operation_id'=>$op,'kind'=>'approved_leave_calendar_refund','signed_half_day_units'=>$units,
                    'operation_key'=>$key.':'.$bucket,'reverses_entry_id'=>$plan['debits'][$bucket]]);
            }
            foreach($plan['refunds'] as $slot)DB::table('leave_calendar_approved_refund_slots')->insert(['refund_id'=>$refundId,'slot_id'=>$slot['slot_id'],
                'allocation_id'=>$slot['allocation_id'],'refund_entry_id'=>$credits[$slot['group']],'created_at'=>now()]);
            if($plan['tabung_burn']>0)foreach($this->totals->allocateTabungFifo($plan['tabung_id'],$plan['tabung_burn']) as $year=>$units){
                DB::table('leave_ledger_entries')->insert(['tabung_account_id'=>$plan['tabung_id'],'actor_id'=>$actor,'balance_operation_id'=>$op,
                    'kind'=>'tabung_calendar_refund_excess_disposal','signed_half_day_units'=>-$units,'source_year'=>$year,'operation_key'=>$key.':burn:'.$year]);
            }
            foreach($plan['historical'] as $id=>$h){
                app(AnnualLateReconciliationService::class)->reconcile($actor,$plan['employee_id'],(int)$id,$plan['tabung_id'],$h['units'],$op,$key,'CALENDAR_REFUND',$refundId);
                $actual=DB::table('leave_late_reconciliations')->where('source_kind','CALENDAR_REFUND')->where('source_id',$refundId)->where('annual_account_id',$id)->first();
                if($actual===null || (int)$actual->transfer_units!==$h['transfer'] || (int)$actual->burn_units!==$h['burn']) throw new DomainException('Rekonsiliasi tahun lama berubah.');
            }
            $released=DB::table('leave_active_slots')->where('reservation_id',$plan['reservation_id'])->where('status','COMMITTED')
                ->whereIn('id',array_column($plan['refunds'],'slot_id'))->update(['status'=>'RELEASED','active_slot_key'=>null,'resolved_at'=>now()]);
            if($released!==count($plan['refunds']))throw new DomainException('Sesi refund berubah.');
            if($plan['tabung_units']>0 || $plan['historical']!==[]){
                $expected=$plan['tabung_before']+$plan['tabung_units']-$plan['tabung_burn']+array_sum(array_column($plan['historical'],'transfer'));
                if((int)DB::table('leave_ledger_entries')->where('tabung_account_id',$plan['tabung_id'])->sum('signed_half_day_units')!==$expected)throw new DomainException('Baki Tabung selepas refund tidak sepadan.');
                $this->totals->allocateTabungFifo($plan['tabung_id'],0);
            }
            DB::table('leave_calendar_approved_notices')->insert(['refund_id'=>$refundId,'recipient_id'=>$request->requester_user_id,'event'=>'CALENDAR_APPROVED_REFUND',
                'request_reference'=>$request->request_key,'message'=>'Refund kalendar selepas pengesahan HR: AL '.($plan['annual_units']/2).' hari, Tabung '.($plan['tabung_units']/2).' hari. Sumber tahun lama tertakluk kepada rekonsiliasi Tabung. Kelulusan asal kekal.','created_at'=>now()]);
        } else {
            DB::table('leave_calendar_usage_resolutions')->insert(['case_id'=>$case->id,'action_id'=>$actionId,'verification_action_id'=>$plan['verification_id'],
                'refund_id'=>null,'preview_token'=>$token,'snapshot'=>json_encode($plan,JSON_THROW_ON_ERROR),'created_at'=>now()]);
        }
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$actor,'action_code'=>'leave.calendar.usage_resolved','target_ref'=>'leave_request:'.$request->id,
            'outcome'=>'SUCCESS','metadata'=>['source'=>'calendar_reconciliation','correlation_id'=>'calendar_review:'.$case->id]]);
    }
}
