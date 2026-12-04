<?php

namespace App\Services\Leave;

use DomainException;
use Illuminate\Support\Facades\DB;

/** HR-confirmed EL hold replacement. Findings do not establish an attendance debit. */
class CalendarPendingElEvidence
{
    /** Conservative same-day scope: every original and proposed session must have ended. */
    public static function assertElapsed(array $slots): void
    {
        $now=now('Asia/Kuala_Lumpur');
        $today=$now->toDateString();
        foreach($slots as $slot){
            $date=$slot['date'];$session=$slot['session'];
            if(!in_array($session,['AM','PM'],true)||$date>$today)throw new DomainException('EL belum tamat atau sesi tidak sah.');
            if($date<$today)continue;
            try{$schedule=app(ConfirmedVersionLookup::class)->workingScheduleFor($date);}
            catch(\Illuminate\Database\QueryException $e){throw $e;}
            catch(\RuntimeException $e){throw new DomainException('Jadual bekerja hari semasa belum dapat disahkan.',previous:$e);}
            $end=$session==='AM'?$schedule->session_boundary:$schedule->work_end;
            if($now->format('H:i:s')<$end)throw new DomainException('Tunggu semua sesi EL asal dan cadangan tamat sebelum mengesahkan pindaan kalendar.');
        }
    }

    /** Historical pending EL: preserve the funded original AL hold and only release a proven decrease. */
    public static function assertHistoricalSource(object $reservation, array $old, array $new): void
    {
        $year=(int)$reservation->leave_year;
        $current=(int)now('Asia/Kuala_Lumpur')->format('Y');
        $keys=fn(array $slots)=>array_map(fn($s)=>$s['date'].':'.$s['session'],$slots);
        $oldKeys=$keys($old);$newKeys=$keys($new);
        if($year>=$current||$new===[]||count($new)>=count($old)||array_diff($newKeys,$oldKeys)!==[]
            || count($old)!==(int)$reservation->requested_units || count(array_unique($oldKeys))!==count($old)
            ||count(array_unique($newKeys))!==count($new)||(int)$reservation->annual_units!==count($old)
            ||(int)$reservation->tabung_units!==0||collect($old)->contains(fn($s)=>(int)substr($s['date'],0,4)!==$year)){
            throw new DomainException('EL tahun lama terhad kepada pengurangan bukan sifar, sumber AL asal yang mencukupi dan tiada penambahan sesi.');
        }
        $alloc=DB::table('leave_reservation_slot_allocations')->where('reservation_id',$reservation->id)->orderBy('leave_date')->orderBy('session_code')->get();
        $account=DB::table('leave_annual_accounts')->where('id',$reservation->annual_account_id)->first();
        $tabung=DB::table('leave_tabung_accounts')->where('id',$reservation->tabung_account_id)->first();
        $close=DB::table('leave_annual_year_closes')->where('annual_account_id',$reservation->annual_account_id)->first();
        if($account===null||$tabung===null||(int)$account->employee_id!==(int)$reservation->employee_id
            ||(int)$account->leave_year!==$year||(int)$tabung->employee_id!==(int)$reservation->employee_id
            ||$alloc->count()!==count($old)||$alloc->map(fn($a)=>$a->leave_date.':'.$a->session_code)->all()!==$oldKeys
            ||$alloc->contains(fn($a)=>$a->allocation_bucket!=='ANNUAL'||(int)$a->units!==1
                ||(int)$a->annual_account_id!==(int)$reservation->annual_account_id||(int)$a->leave_year!==$year
                ||$a->tabung_account_id!==null||$a->source_year!==null)
            ||($close!==null&&((int)$close->employee_id!==(int)$reservation->employee_id||(int)$close->tabung_account_id!==(int)$tabung->id))){
            throw new DomainException('Bukti akaun atau sesi EL tahun lama tidak lengkap.');
        }
        $posted=(int)DB::table('leave_ledger_entries')->where('annual_account_id',$account->id)->sum('signed_half_day_units');
        $pending=app(LedgerPostedTotals::class)->pendingAnnualUnits((int)$account->id);
        if($posted<$pending||($reservation->status==='ACTIVE'&&$pending<count($old)))throw new DomainException('Tempahan tahun lama mempunyai defisit; semakan HR diperlukan.');
        if($close!==null){
            $cap=(new TabungCapacity)->confirmedCapFor((int)$reservation->employee_id,$current);
            $balance=(int)DB::table('leave_ledger_entries')->where('tabung_account_id',$tabung->id)->sum('signed_half_day_units');
            if($cap===null||$balance<0||$balance>$cap)throw new DomainException('Sahkan had dan baki Tabung tahun semasa sebelum rekonsiliasi.');
        }
    }

    public static function requirements(array $old, array $new, int $requestId, string $requestKey): array
    {
        $index = fn (array $slots) => collect($slots)->keyBy(fn ($s) => $s['date'].':'.$s['session'])->all();
        $oldMap=$index($old); $newMap=$index($new); $requirements=[];
        foreach ([['slots'=>array_diff_key($oldMap,$newMap),'finding'=>'NOT_USED'],
            ['slots'=>array_diff_key($newMap,$oldMap),'finding'=>'ABSENCE_CONFIRMED']] as $group) {
            foreach ($group['slots'] as $s) {
                $requirements[]=['key'=>$requestId.':'.$s['date'].':'.$s['session'],'request_id'=>$requestId,'request_key'=>$requestKey,
                    'date'=>$s['date'],'session'=>$s['session'],'finding'=>$group['finding']];
            }
        }
        return $requirements;
    }

    private function normalize(array $input): array
    {
        $out=[];
        foreach ($input as $row) {
            $key=$row['key']??''; $finding=$row['finding']??''; $ref=trim($row['evidence_reference']??'');
            if (!is_string($key) || $key==='' || isset($out[$key]) || !in_array($finding,['NOT_USED','ABSENCE_CONFIRMED'],true)
                || $ref==='' || mb_strlen($ref)>120) throw new DomainException('Dapatan dan rujukan bukti EL mesti lengkap dan unik.');
            $out[$key]=['key'=>$key,'finding'=>$finding,'evidence_reference'=>$ref];
        }
        ksort($out);
        return $out;
    }

    public function prepare(array $plans,array $input): array
    {
        $requirements=collect(array_merge([], ...array_column($plans,'el_changes')))->keyBy('key');
        $provided=$this->normalize($input);
        if ($requirements->count()!==count($provided)) throw new DomainException('Lengkapkan pengesahan semua sesi EL berdasarkan preview terkini.');
        $result=[];
        foreach ($provided as $key=>$row) {
            $expected=$requirements->get($key);
            if ($expected===null || $expected['finding']!==$row['finding']) throw new DomainException('Dapatan EL tidak sepadan dengan sesi yang hendak diganti.');
            $result[$expected['request_id']][]=$row;
        }
        return $result;
    }

    public function record(int $caseId,int $actor,array $plan,array $findings): void
    {
        if (DB::transactionLevel()<1 || (int)auth()->id()!==$actor || !auth()->user()?->can('leave.attendance.review')
            || $plan['request']['leave_type']!=='EL' || $plan['new']===[] || $plan['old']===$plan['new']) {
            throw new DomainException('Pengesahan HR bagi penggantian EL diperlukan.');
        }
        self::assertElapsed([...$plan['old'],...$plan['new']]);
        $this->prepare([$plan],$findings);
        DB::table('leave_calendar_pending_el_evidence')->insert(['case_id'=>$caseId,'actor_id'=>$actor,
            'new_slots_hash'=>hash('sha256',json_encode($plan['new'],JSON_THROW_ON_ERROR)),
            'findings'=>json_encode(array_values($this->normalize($findings)),JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }

    public function assertReplay(int $version,array $input): void
    {
        $stored=[];
        foreach (DB::table('leave_calendar_pending_el_evidence as e')->join('leave_calendar_pending_cases as c','c.id','=','e.case_id')
            ->where('c.calendar_version_id',$version)->pluck('e.findings') as $json) {
            $stored=[...$stored,...json_decode($json,true,flags:JSON_THROW_ON_ERROR)];
        }
        if ($this->normalize($stored)!==$this->normalize($input)) throw new DomainException('Pindaan telah diaktifkan dengan dapatan EL yang berbeza.');
    }
}
