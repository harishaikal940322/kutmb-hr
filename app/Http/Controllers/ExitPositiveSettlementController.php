<?php
namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\Leave\ExitPositiveSettlementService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ExitPositiveSettlementController extends Controller
{
    private function scope(Request $request,int $caseId): array
    {
        abort_unless(DB::getDatabaseName()==='kutmb_hr_dev' && $request->user()->status==='ACTIVE'
            && ($request->user()->can('leave.settlement.prepare') || $request->user()->can('leave.settlement.confirm')),403);
        foreach(['leave_calendar_confirmation_guard','leave_working_schedule_guard'] as $guard) abort_if(DB::table($guard)->where('id',1)->lockForUpdate()->first()===null,503);
        $case=DB::table('employee_exit_cases')->where('id',$caseId)->first();
        abort_if($case===null,404);
        $employee=DB::table('employees')->where('id',$case->employee_id)->lockForUpdate()->first();
        abort_if($employee===null || (int)$employee->user_id===(int)$request->user()->id,404);
        abort_unless(DB::table('employee_exit_confirmations')->where('case_id',$caseId)->exists()&&!DB::table('employee_exit_case_retirements')->where('case_id',$caseId)->exists(),409);
        return [$case,$employee];
    }
    public function show(Request $request,int $caseId,ExitPositiveSettlementService $service): Response
    {
        $props=DB::transaction(function()use($request,$caseId,$service):array{
            [$case,$employee]=$this->scope($request,$caseId);
            $snapshot=null;$report=null;$reason=null;
            try{[$report,$snapshot]=$service->confirmedSnapshot($employee,$case);}catch(DomainException $e){$reason=$e->getMessage();}
            $rows=DB::table('employee_exit_positive_payments as p')->join('employee_exit_final_reports as report','report.id','=','p.report_id')
                ->leftJoin('employee_exit_positive_payment_decisions as d','d.payment_id','=','p.id')->where('report.case_id',$caseId)->orderByDesc('p.id')
                ->paginate(10,['p.id','p.report_id','p.paid_on','p.payment_reference','p.annual_units','p.tabung_units','p.note','p.prepared_by','d.decision','d.reference as decision_reference','d.balance_operation_id'])
                ->through(fn($row)=>[...(array)$row,'can_decide'=>$row->decision===null && (int)$row->prepared_by!==(int)$request->user()->id && $request->user()->can('leave.settlement.confirm')]);
            $live=$service::hasLivePayment((int)$employee->id);
            return ['caseId'=>$caseId,'displayName'=>$employee->display_name,'officialEnd'=>$case->official_end,'today'=>now('Asia/Kuala_Lumpur')->toDateString(),
                'reportId'=>$report?->id,'token'=>$report?->snapshot_hash,'snapshot'=>$snapshot,'reason'=>$reason,'rows'=>$rows,
                'canPrepare'=>$request->user()->can('leave.settlement.prepare')&&!$live,'closed'=>$service::hasClosedPayment((int)$employee->id)];
        },3);
        return Inertia::render('employees/ExitPositiveSettlement',$props);
    }
    public function store(Request $request,int $caseId,ExitPositiveSettlementService $service): RedirectResponse
    {
        $data=$request->validate(['key'=>['required','uuid'],'report_id'=>['required','integer'],'token'=>['required','string','size:64'],'paid_on'=>['required','date_format:Y-m-d'],
            'payment_reference'=>['required','string','max:120'],'annual_units'=>['required','integer','min:0'],'tabung_units'=>['required','integer','min:0'],'note'=>['required','string','max:1000'],'acknowledge'=>['accepted']]);
        try{DB::transaction(function()use($request,$caseId,$service,$data):void{
            [$case,$employee]=$this->scope($request,$caseId);
            $reference=trim($data['payment_reference']);$note=trim($data['note']);
            if($reference===''||$note==='')throw new DomainException('Rujukan pembayaran dan catatan diperlukan.');
            $old=DB::table('employee_exit_positive_payments')->where('operation_key',$data['key'])->first();
            if($old!==null){
                if((int)$old->employee_id===(int)$employee->id&&(int)$old->report_id===(int)$data['report_id']&&(int)$old->prepared_by===(int)$request->user()->id
                    &&hash_equals($old->snapshot_hash,$data['token'])&&$old->paid_on===$data['paid_on']&&$old->payment_reference===$reference
                    &&(int)$old->annual_units===(int)$data['annual_units']&&(int)$old->tabung_units===(int)$data['tabung_units']&&$old->note===$note)return;
                throw new DomainException('Kunci operasi sudah digunakan.');
            }
            if($service::hasLivePayment((int)$employee->id))throw new DomainException('Bukti pembayaran sedang disemak atau baki telah ditutup.');
            [$report,$s]=$service->confirmedSnapshot($employee,$case);
            if((int)$report->id!==(int)$data['report_id']||!hash_equals($report->snapshot_hash,$data['token'])
                ||(int)$data['annual_units']!==$s['payout_annual_units']||(int)$data['tabung_units']!==$s['payout_tabung_units']
                ||$data['paid_on']<$case->official_end||$data['paid_on']>now('Asia/Kuala_Lumpur')->toDateString())throw new DomainException('Bukti bayaran, tarikh atau jumlah hari tidak sepadan dengan laporan aktif.');
            $id=DB::table('employee_exit_positive_payments')->insertGetId(['employee_id'=>$employee->id,'report_id'=>$report->id,'operation_key'=>$data['key'],'prepared_by'=>$request->user()->id,
                'paid_on'=>$data['paid_on'],'payment_reference'=>$reference,'annual_units'=>$data['annual_units'],'tabung_units'=>$data['tabung_units'],'note'=>$note,'snapshot_hash'=>$report->snapshot_hash,'created_at'=>now()]);
            $this->audit($request,$id,'prepared');
        },3);}catch(DomainException $e){throw ValidationException::withMessages(['payment_reference'=>$e->getMessage()]);}
        return back()->with('success','Bukti pembayaran direkodkan. Baki belum berubah.');
    }
    public function decide(Request $request,int $caseId,int $payment,ExitPositiveSettlementService $service): RedirectResponse
    {
        $data=$request->validate(['decision'=>['required','in:APPROVED,REJECTED'],'reference'=>['required','string','max:120'],'acknowledge'=>['accepted']]);
        try{DB::transaction(function()use($request,$caseId,$payment,$service,$data):void{
            [$case,$employee]=$this->scope($request,$caseId);
            $row=DB::table('employee_exit_positive_payments as p')->join('employee_exit_final_reports as report','report.id','=','p.report_id')
                ->where('p.id',$payment)->where('report.case_id',$caseId)->where('p.employee_id',$employee->id)->first(['p.*']);
            abort_if($row===null,404);abort_if((int)$row->prepared_by===(int)$request->user()->id,403);
            $reference=trim($data['reference']);if($reference==='')throw new DomainException('Rujukan keputusan diperlukan.');
            $old=DB::table('employee_exit_positive_payment_decisions')->where('payment_id',$payment)->first();
            if($old!==null){
                if((int)$old->actor_id===(int)$request->user()->id&&$old->decision===$data['decision']&&$old->reference===$reference)return;
                throw new DomainException('Keputusan telah direkodkan.');
            }
            $op=$data['decision']==='APPROVED'?$service->post($employee,$case,$row,(int)$request->user()->id):null;
            DB::table('employee_exit_positive_payment_decisions')->insert(['payment_id'=>$payment,'actor_id'=>$request->user()->id,'decision'=>$data['decision'],'reference'=>$reference,'balance_operation_id'=>$op,'created_at'=>now()]);
            $this->audit($request,$payment,strtolower($data['decision']));
        },3);}catch(DomainException $e){throw ValidationException::withMessages(['reference'=>$e->getMessage()]);}
        return back()->with('success','Keputusan direkodkan.');
    }
    private function audit(Request $request,int $id,string $action):void{
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$request->user()->id,'action_code'=>'hr.employee.exit_positive.'.$action,'target_ref'=>'exit_payment:'.$id,'outcome'=>'SUCCESS','metadata'=>['source'=>'employee_exit_ui','changed_fields'=>['exit_payment']]]);
    }
}
