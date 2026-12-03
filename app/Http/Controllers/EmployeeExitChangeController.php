<?php
namespace App\Http\Controllers;

use App\Models\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeExitChangeController extends Controller
{
    private function scope(Request $request,int $caseId): array
    {
        abort_unless(DB::getDatabaseName()==='kutmb_hr_dev' && $request->user()->status==='ACTIVE'
            && ($request->user()->can('leave.settlement.prepare') || $request->user()->can('leave.settlement.confirm')),403);
        foreach (['leave_calendar_confirmation_guard','leave_working_schedule_guard','office_assignment_guard'] as $guard) {
            abort_if(DB::table($guard)->where('id',1)->lockForUpdate()->first()===null,503);
        }
        $case=DB::table('employee_exit_cases')->where('id',$caseId)->first();
        abort_if($case===null,404);
        $employee=DB::table('employees')->where('id',$case->employee_id)->lockForUpdate()->first();
        abort_if($employee===null || (int)$employee->user_id===(int)$request->user()->id,404);
        return [$case,$employee,DB::table('employee_exit_confirmations')->where('case_id',$caseId)->exists(),
            DB::table('employee_exit_case_retirements')->where('case_id',$caseId)->first()];
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['reason'=>$message]); }

    private function impact(object $employee,object $case,?string $end): ?string
    {
        if ($employee->service_end!==$case->official_end) return 'Tarikh profil tidak lagi sepadan.';
        if (DB::table('leave_exit_settlements')->where('employee_id',$employee->id)->exists() || \App\Services\Leave\ExitPositiveSettlementService::hasLivePayment((int)$employee->id)) return 'Penyelesaian baki sudah wujud; rekonsiliasi transaksi diperlukan sebelum pindaan.';
        $firstYear=(int)substr(min($case->official_end,$end??$case->official_end),0,4);
        if (DB::table('leave_annual_year_closes as c')->join('leave_annual_accounts as a','a.id','=','c.annual_account_id')->where('a.employee_id',$employee->id)->where('a.leave_year','>=',$firstYear)->exists()) return 'Akaun tahun terjejas sudah ditutup.';
        if ($end===null) return null;
        if ($end===$case->official_end || $end<$employee->service_start || ($employee->confirmation_date!==null && $end<$employee->confirmation_date)
            || ($case->notice_received_on!==null && $end<$case->notice_received_on)
            || ($case->exit_type==='RETIREMENT' && CarbonImmutable::parse($end)->endOfMonth()->toDateString()!==$end)) return 'Tarikh pengganti tidak sah.';
        if (DB::table('employee_assignments')->where('employee_id',$employee->id)->where(fn($q)=>$q->where('effective_from','>',$end)->orWhere('effective_to','>',$end))->exists()) return 'Penempatan selepas tarikh baharu perlu disemak.';
        if (DB::table('leave_active_slots')->where('employee_id',$employee->id)->whereIn('status',['ACTIVE','COMMITTED'])->where('leave_date','>',$end)->exists()
            || DB::table('leave_requests as r')->join('leave_request_revisions as rev',fn($j)=>$j->on('rev.request_id','=','r.id')->on('rev.revision','=','r.current_revision'))
                ->leftJoin('leave_request_range_intents as intent','intent.revision_id','=','rev.id')->where('r.employee_id',$employee->id)
                ->whereNotIn('r.status',['REJECTED','CANCELLED','WITHDRAWN'])->where(fn($q)=>$q->whereNull('intent.revision_id')->orWhere('intent.ends_on','>',$end))->exists()) return 'Permohonan terjejas atau julat asal tidak lengkap; rekonsiliasi dahulu.';
        if (DB::table('leave_annual_accounts as a')->join('leave_ledger_entries as l','l.annual_account_id','=','a.id')->where('a.employee_id',$employee->id)->where('a.leave_year','>',(int)substr($end,0,4))->exists()) return 'Kredit/transaksi tahun selepas tarikh baharu perlu direkonsiliasi.';
        return null;
    }

    public function show(Request $request,int $caseId): Response
    {
        $props=DB::transaction(function()use($request,$caseId):array{
            [$case,$employee,$confirmed,$retired]=$this->scope($request,$caseId);
            $rows=DB::table('employee_exit_case_changes as c')->leftJoin('employee_exit_case_change_results as r','r.change_id','=','c.id')
                ->where('c.case_id',$caseId)->orderByDesc('c.id')->paginate(10,['c.id','c.action','c.new_end','c.reason','c.reference','c.prepared_by','c.created_at','r.decision','r.reference as decision_reference'])
                ->through(fn($row)=>[...(array)$row,'can_decide'=>$row->decision===null && $retired===null && (int)$row->prepared_by!==(int)$request->user()->id && $request->user()->can('leave.settlement.confirm')]);
            return ['caseId'=>$caseId,'displayName'=>$employee->display_name,'officialEnd'=>$case->official_end,'confirmed'=>$confirmed,
                'retired'=>$retired?->action,'replacementId'=>$retired?->replacement_case_id,'rows'=>$rows,
                'canPrepare'=>$retired===null && $request->user()->can('leave.settlement.prepare'),
                'blocker'=>$confirmed && $retired===null?$this->impact($employee,$case,null):null];
        },3);
        return Inertia::render('employees/ExitChanges',$props);
    }

    public function store(Request $request,int $caseId): RedirectResponse
    {
        $data=$request->validate(['key'=>['required','uuid'],'action'=>['required','in:AMEND,CANCEL'],'new_end'=>['nullable','date_format:Y-m-d','required_if:action,AMEND'],'reason'=>['required','string','max:1000'],'reference'=>['required','string','max:120']]);
        DB::transaction(function()use($request,$caseId,$data):void{
            [$case,$employee,$confirmed,$retired]=$this->scope($request,$caseId);
            $reason=trim($data['reason']);$reference=trim($data['reference']);$end=$data['new_end']??null;
            if($reason===''||$reference===''||($data['action']==='CANCEL'&&$end!==null))$this->fail('Sebab dan rujukan diperlukan; tarikh baharu hanya untuk pindaan.');
            $old=DB::table('employee_exit_case_changes')->where('operation_key',$data['key'])->first();
            if($old!==null){
                if((int)$old->case_id===$caseId&&(int)$old->prepared_by===(int)$request->user()->id&&$old->action===$data['action']&&$old->new_end===$end&&$old->reason===$reason&&$old->reference===$reference)return;
                $this->fail('Kunci operasi telah digunakan.');
            }
            if($retired!==null)$this->fail('Kes telah ditutup.');
            if(!$confirmed&&$data['action']!=='CANCEL')$this->fail('Batalkan draf dan cipta kes baharu untuk membetulkan tarikh.');
            if(DB::table('employee_exit_case_changes as c')->where('c.case_id',$caseId)->whereNotExists(fn($q)=>$q->from('employee_exit_case_change_results as r')->whereColumn('r.change_id','c.id'))->exists())$this->fail('Terdapat pindaan atau pembatalan pending.');
            $id=DB::table('employee_exit_case_changes')->insertGetId(['case_id'=>$caseId,'operation_key'=>$data['key'],'action'=>$data['action'],'new_end'=>$end,
                'expected_profile_end'=>$employee->service_end,'expected_start'=>$employee->service_start,'expected_confirmation'=>$employee->confirmation_date,'was_confirmed'=>$confirmed,
                'prepared_by'=>$request->user()->id,'reference'=>$reference,'reason'=>$reason,'created_at'=>now()]);
            $this->audit($request,$id,'prepared');
            if(!$confirmed){
                DB::table('employee_exit_case_change_results')->insert(['change_id'=>$id,'actor_id'=>$request->user()->id,'decision'=>'APPROVED','reference'=>$reference,'created_at'=>now()]);
                DB::table('employee_exit_case_retirements')->insert(['case_id'=>$caseId,'change_id'=>$id,'action'=>'CANCEL','created_at'=>now()]);
                $this->audit($request,$id,'draft_cancelled');
            }
        },3);
        return back()->with('success','Tindakan direkodkan. Kes disahkan hanya berubah selepas kelulusan bebas.');
    }

    public function decide(Request $request,int $caseId,int $change): RedirectResponse
    {
        $data=$request->validate(['decision'=>['required','in:APPROVED,REJECTED'],'reference'=>['required','string','max:120'],'acknowledge'=>['accepted']]);
        DB::transaction(function()use($request,$caseId,$change,$data):void{
            [$case,$employee,$confirmed,$retired]=$this->scope($request,$caseId);
            $row=DB::table('employee_exit_case_changes')->where('id',$change)->where('case_id',$caseId)->first();
            abort_if($row===null,404);abort_if((int)$row->prepared_by===(int)$request->user()->id,403);
            $reference=trim($data['reference']);if($reference==='')$this->fail('Rujukan keputusan diperlukan.');
            $old=DB::table('employee_exit_case_change_results')->where('change_id',$change)->first();
            if($old!==null){if((int)$old->actor_id===(int)$request->user()->id&&$old->decision===$data['decision']&&$old->reference===$reference)return;$this->fail('Keputusan sudah direkodkan.');}
            if($retired!==null||!$confirmed||!(bool)$row->was_confirmed)$this->fail('Status kes sudah berubah.');
            $replacement=null;
            if($data['decision']==='APPROVED'){
                if($employee->service_end!==$row->expected_profile_end||$employee->service_start!==$row->expected_start||$employee->confirmation_date!==$row->expected_confirmation)$this->fail('Profil berubah selepas draf.');
                $block=$this->impact($employee,$case,$row->new_end);if($block!==null)$this->fail($block);
                if($row->action==='AMEND'){
                    $replacement=DB::table('employee_exit_cases')->insertGetId(['employee_id'=>$employee->id,'exit_type'=>$case->exit_type,'notice_received_on'=>$case->notice_received_on,'official_end'=>$row->new_end,'reference'=>$row->reference,'created_by'=>$row->prepared_by,'created_at'=>now()]);
                    DB::table('employee_exit_profile_baselines')->insert(['case_id'=>$replacement,'service_start'=>$employee->service_start,'confirmation_date'=>$employee->confirmation_date,'service_end'=>$employee->service_end,'created_at'=>now()]);
                    if($row->new_end<now('Asia/Kuala_Lumpur')->toDateString())DB::table('employee_exit_retrospective_evidence')->insert(['case_id'=>$replacement,'reason'=>$row->reason,'created_at'=>now()]);
                    DB::table('employee_exit_confirmations')->insert(['case_id'=>$replacement,'confirmed_by'=>$request->user()->id,'reference'=>$reference,'created_at'=>now()]);
                }
                DB::table('employees')->where('id',$employee->id)->update(['service_end'=>$row->new_end,'updated_at'=>now()]);
                DB::table('employee_exit_case_retirements')->insert(['case_id'=>$caseId,'change_id'=>$change,'replacement_case_id'=>$replacement,'action'=>$row->action,'created_at'=>now()]);
            }
            DB::table('employee_exit_case_change_results')->insert(['change_id'=>$change,'actor_id'=>$request->user()->id,'decision'=>$data['decision'],'reference'=>$reference,'created_at'=>now()]);
            $this->audit($request,$change,strtolower($data['decision']));
        },3);
        return back()->with('success','Keputusan pindaan/pembatalan direkodkan.');
    }

    private function audit(Request $request,int $id,string $action):void{
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$request->user()->id,'action_code'=>'hr.employee.exit_change.'.$action,'target_ref'=>'exit_change:'.$id,'outcome'=>'SUCCESS','metadata'=>['source'=>'employee_exit_ui','changed_fields'=>['exit_case']]]);
    }
}
