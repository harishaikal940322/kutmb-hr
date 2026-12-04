<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Independent HR evidence for an EL submitted on an absence date. No ledger writes. */
class ElSameDayAbsenceReview
{
    private function slots(object $r, object $rev): ?array
    {
        if ($r->leave_type !== 'EL') return null;
        $submitted = CarbonImmutable::parse($r->created_at, config('app.timezone'))->setTimezone('Asia/Kuala_Lumpur')->toDateString();
        $days = DB::table('leave_request_days')->where('revision_id',$rev->id)->orderBy('leave_date')->orderBy('session_code')->get();
        if (! $days->contains(fn($d)=>$d->leave_date >= $submitted)) return null;
        if ($days->isEmpty() || $days->count() !== (int)$rev->requested_units
            || $days->contains(fn($d)=>$d->leave_date>$submitted || !in_array($d->session_code,['AM','PM'],true))) {
            throw new DomainException('Sesi asal EL tidak lengkap atau tidak sah.');
        }
        return $days->map(fn($d)=>['key'=>$d->leave_date.':'.$d->session_code,'date'=>$d->leave_date,'session'=>$d->session_code])->all();
    }

    private function reason(object $r,object $rev,array $slots): ?string
    {
        if (!in_array($r->status,ElEvidenceService::PENDING,true) || (int)$r->current_revision!==(int)$rev->revision
            || $r->attendance_review_required) return 'Revision tidak lagi pending atau terdapat semakan kehadiran lain.';
        $reservation=DB::table('leave_reservations')->where('id',$rev->reservation_id)->first();
        if ($reservation===null || $reservation->status!=='ACTIVE' || (int)$reservation->employee_id!==(int)$r->employee_id
            || $reservation->request_key!==$r->request_key || (int)$reservation->revision!==(int)$rev->revision
            || (int)$reservation->requested_units!==count($slots)) return 'Tempahan asal tidak sepadan.';
        $year=(int)now('Asia/Kuala_Lumpur')->format('Y');
        if ((int)$reservation->leave_year!==$year || DB::table('leave_annual_year_closes')->where('annual_account_id',$reservation->annual_account_id)->exists()) {
            return 'Akaun tahun terdahulu atau telah ditutup memerlukan rekonsiliasi berasingan.';
        }
        $active=DB::table('leave_active_slots')->where('reservation_id',$reservation->id)->where('status','ACTIVE')->orderBy('leave_date')->orderBy('session_code')->get();
        if ($active->count()!==count($slots) || $active->contains(fn($s)=>(int)$s->employee_id!==(int)$r->employee_id)
            || $active->map(fn($s)=>$s->leave_date.':'.$s->session_code)->all()!==array_column($slots,'key')) return 'Sesi tempahan aktif tidak sepadan.';
        $now=now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s');
        foreach($slots as $slot) {
            try {
                $schedule=app(ConfirmedVersionLookup::class)->workingScheduleFor($slot['date']);
            } catch (\Illuminate\Database\QueryException $e) { throw $e; }
            catch (\RuntimeException $e) { return 'Jadual bekerja yang disahkan diperlukan.'; }
            $end=$slot['session']==='AM'?$schedule->session_boundary:$schedule->work_end;
            if ($now<$slot['date'].' '.$end) return 'Semua sesi mesti tamat sebelum HR boleh mengesahkan ketidakhadiran.';
        }
        return null;
    }

    private function latest(int $revision): ?object
    {
        return DB::table('leave_el_absence_confirmations')->where('revision_id',$revision)->orderByDesc('id')->first();
    }

    private function confirmed(?object $latest,array $slots): bool
    {
        if ($latest===null || !hash_equals($latest->slots_hash,hash('sha256',json_encode($slots,JSON_THROW_ON_ERROR)))) return false;
        $findings=json_decode($latest->findings,true,flags:JSON_THROW_ON_ERROR);
        return array_column($findings,'key')===array_column($slots,'key')
            && collect($findings)->every(fn($f)=>$f['finding']==='ABSENCE_CONFIRMED');
    }

    public function view(object $r,object $rev): ?array
    {
        try {$slots=$this->slots($r,$rev);} catch(DomainException $e){return ['revision_id'=>(int)$rev->id,'slots'=>[],'can_record'=>false,'reason'=>$e->getMessage(),'latest'=>null,'confirmed'=>false];}
        if ($slots===null) return null;
        $reason=$this->reason($r,$rev,$slots);$latest=$this->latest((int)$rev->id);
        return ['revision_id'=>(int)$rev->id,'slots'=>$slots,'can_record'=>$reason===null,'reason'=>$reason,
            'confirmed'=>$this->confirmed($latest,$slots),'latest'=>$latest===null?null:[
                'evidence_reference'=>$latest->evidence_reference,'findings'=>json_decode($latest->findings,true,flags:JSON_THROW_ON_ERROR),'created_at'=>$latest->created_at]];
    }

    public function record(object $r,object $rev,int $actor,array $data): void
    {
        app(ElEvidenceService::class)->assertLocal();
        $user=User::query()->find($actor);
        if(DB::transactionLevel()<1 || (int)auth()->id()!==$actor || $user===null || $user->status!=='ACTIVE'
            || !app(ElEvidenceService::class)->hr($user) || (int)$r->requester_user_id===$actor
            || (int)$data['revision_id']!==(int)$rev->id) throw new DomainException('Pengesahan HR untuk revision semasa diperlukan.');
        $slots=$this->slots($r,$rev);
        if($slots===null) throw new DomainException('EL ini bukan permohonan pada hari ketidakhadiran.');
        $ref=trim($data['evidence_reference']);$byKey=collect($data['findings'])->keyBy('key');
        if($ref===''||$byKey->count()!==count($slots)||count($data['findings'])!==count($slots))throw new DomainException('Lengkapkan semua dapatan dan rujukan bukti.');
        $findings=[];
        foreach($slots as $slot){$f=$byKey->get($slot['key']);if($f===null||!in_array($f['finding'],['ABSENCE_CONFIRMED','NO_ABSENCE_CONFIRMED','UNCONFIRMED'],true))throw new DomainException('Dapatan sesi tidak sepadan.');$findings[]=['key'=>$slot['key'],'finding'=>$f['finding']];}
        $hash=hash('sha256',json_encode($slots,JSON_THROW_ON_ERROR));$json=json_encode($findings,JSON_THROW_ON_ERROR);
        $old=DB::table('leave_el_absence_confirmations')->where('operation_key',$data['key'])->first();
        if($old!==null){
            if((int)$old->revision_id!==(int)$rev->id||(int)$old->reviewer_id!==$actor||$old->evidence_reference!==$ref||$old->slots_hash!==$hash
                ||json_decode($old->findings,true,flags:JSON_THROW_ON_ERROR)!==$findings)throw new DomainException('Kunci operasi digunakan dengan dapatan berbeza.');
            return;
        }
        if(($reason=$this->reason($r,$rev,$slots))!==null)throw new DomainException($reason);
        $id=DB::table('leave_el_absence_confirmations')->insertGetId(['revision_id'=>$rev->id,'reviewer_id'=>$actor,'operation_key'=>$data['key'],
            'slots_hash'=>$hash,'findings'=>$json,'evidence_reference'=>$ref,'created_at'=>now()]);
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$actor,'action_code'=>'leave.el.same_day_absence_recorded','target_ref'=>'leave_request:'.$r->id,
            'outcome'=>'SUCCESS','metadata'=>['source'=>'el_absence_review','correlation_id'=>'el_absence:'.$id]]);
    }

    /** Read-only preview of the same funding gate used by the existing rejection writer. */
    public function funding(object $r, object $rev): ?array
    {
        if ($r->leave_type !== 'EL' || !in_array($r->status, ElEvidenceService::PENDING, true)) return null;
        $reservation=DB::table('leave_reservations')->where('id',$rev->reservation_id)->first();
        if ($reservation===null || $reservation->status!=='ACTIVE' || (int)$reservation->employee_id!==(int)$r->employee_id
            || $reservation->request_key!==$r->request_key || (int)$reservation->revision!==(int)$rev->revision) return null;
        $annual=DB::table('leave_annual_accounts')->where('id',$reservation->annual_account_id)->first();
        $tabung=DB::table('leave_tabung_accounts')->where('id',$reservation->tabung_account_id)->first();
        if ($annual===null || $tabung===null || (int)$annual->employee_id!==(int)$r->employee_id || (int)$tabung->employee_id!==(int)$r->employee_id) return null;
        $postedAnnual=(int)DB::table('leave_ledger_entries')->where('annual_account_id',$annual->id)->sum('signed_half_day_units');
        $postedTabung=(int)DB::table('leave_ledger_entries')->where('tabung_account_id',$tabung->id)->sum('signed_half_day_units');
        $a=(int)$reservation->annual_units;$t=(int)$reservation->tabung_units;
        return ['year'=>(int)$annual->leave_year,'annual_required'=>$a,'tabung_required'=>$t,
            'annual_posted'=>$postedAnnual,'tabung_posted'=>$postedTabung,
            'annual_shortfall'=>$a>0?max(0,$a-$postedAnnual):0,'tabung_shortfall'=>$t>0?max(0,$t-$postedTabung):0];
    }

    /** Only a generic rejection gate is returned to the currently assigned approver. */
    public function rejectionDisabledReason(int $requestId,int $revisionId): ?string
    {
        $r=DB::table('leave_requests')->where('id',$requestId)->first();
        $rev=DB::table('leave_request_revisions')->where('id',$revisionId)->where('request_id',$requestId)->first();
        if ($r===null||$rev===null||(int)$r->current_revision!==(int)$rev->revision) return 'Revision EL berubah. Muat semula.';
        try {
            $slots=$this->slots($r,$rev);
            if($slots!==null) $this->assertConfirmed($r,$rev);
        } catch (DomainException $e) { return $e->getMessage(); }
        $funding=$this->funding($r,$rev);
        if ($funding===null) return 'Sumber tempahan EL perlu disemak HR.';
        if ($funding['annual_shortfall']>0||$funding['tabung_shortfall']>0) return 'Baki penolakan EL tidak mencukupi. Rujuk HR.';
        return null;
    }

    public function assertConfirmed(object $r,object $rev): void
    {
        $slots=$this->slots($r,$rev);
        if($slots===null||($reason=$this->reason($r,$rev,$slots))!==null)throw new DomainException($reason??'Sesi EL hari semasa tidak sepadan.');
        if(!$this->confirmed($this->latest((int)$rev->id),$slots))throw new DomainException('Penolakan EL hari semasa memerlukan pengesahan HR bahawa semua sesi ketidakhadiran benar-benar berlaku. Jika dapatan bercampur atau belum pasti, rujuk HR.');
    }
}
