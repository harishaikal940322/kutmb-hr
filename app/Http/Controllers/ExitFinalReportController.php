<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\Leave\ExitFinalReportService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ExitFinalReportController extends Controller
{
    private function scope(Request $request,int $caseId): array
    {
        abort_unless(DB::getDatabaseName()==='kutmb_hr_dev' && $request->user()->status==='ACTIVE'
            && ($request->user()->can('leave.settlement.prepare') || $request->user()->can('leave.settlement.confirm')),403);
        foreach (['leave_calendar_confirmation_guard','leave_working_schedule_guard'] as $guard) {
            abort_if(DB::table($guard)->where('id',1)->lockForUpdate()->first()===null,503);
        }
        $case=DB::table('employee_exit_cases')->where('id',$caseId)->first();
        abort_if($case===null,404);
        $employee=DB::table('employees')->where('id',$case->employee_id)->lockForUpdate()->first();
        abort_if($employee===null || (int)$employee->user_id===(int)$request->user()->id,404);
        abort_unless(DB::table('employee_exit_confirmations')->where('case_id',$caseId)->exists(),409);
        return [$case,$employee];
    }

    public function show(Request $request,int $caseId,ExitFinalReportService $service): Response
    {
        $data=DB::transaction(function () use ($request,$caseId,$service): array {
            [$case,$employee]=$this->scope($request,$caseId);
            $snapshot=null; $reason=null;
            try { $snapshot=$service->snapshot($employee,$case); } catch (DomainException $e) { $reason=$e->getMessage(); }
            $confirmed=DB::table('employee_exit_report_confirmations')->where('case_id',$caseId)->first();
            $reports=DB::table('employee_exit_final_reports')->where('case_id',$caseId)->orderByDesc('id')->paginate(10)
                ->through(function ($row) use ($service,$snapshot,$confirmed,$request): array {
                    return ['id'=>$row->id,'created_at'=>$row->created_at,'attendance_reference'=>$row->attendance_reference,
                        'last_attended_on'=>$row->last_attended_on,'verified_approved_units'=>$row->verified_approved_units,
                        'snapshot'=>json_decode($row->snapshot,true,512,JSON_THROW_ON_ERROR),
                        'confirmed'=>$confirmed!==null && (int)$confirmed->report_id===(int)$row->id,
                        'current'=>$snapshot!==null && hash_equals($row->snapshot_hash,$service->fingerprint($snapshot)),
                        'can_confirm'=>$confirmed===null && $request->user()->can('leave.settlement.confirm') && (int)$row->prepared_by!==(int)$request->user()->id];
                });
            return ['caseId'=>$caseId,'displayName'=>$employee->display_name,'officialEnd'=>$case->official_end,'snapshot'=>$snapshot,
                'token'=>$snapshot===null?null:$service->fingerprint($snapshot),'reason'=>$reason,'reports'=>$reports,
                'canPrepare'=>$request->user()->can('leave.settlement.prepare') && $confirmed===null,'confirmedReportId'=>$confirmed->report_id??null,
                'confirmationReference'=>$confirmed->reference??null];
        },3);
        return Inertia::render('employees/ExitFinalReport',$data);
    }

    public function prepare(Request $request,int $caseId,ExitFinalReportService $service): RedirectResponse
    {
        $data=$request->validate(['key'=>['required','uuid'],'token'=>['required','string','size:64'],'attendance_reference'=>['required','string','max:120'],
            'last_attended_on'=>['nullable','date_format:Y-m-d'],'verified_approved_units'=>['required','integer','min:0'],'acknowledge'=>['accepted']]);
        try {
            DB::transaction(function () use ($request,$caseId,$service,$data): void {
                [$case,$employee]=$this->scope($request,$caseId);
                $ref=trim($data['attendance_reference']);
                if ($ref==='') throw new DomainException('Rujukan rekod kehadiran diperlukan.');
                $old=DB::table('employee_exit_final_reports')->where('operation_key',$data['key'])->first();
                if ($old!==null) {
                    if ((int)$old->case_id===$caseId && (int)$old->prepared_by===(int)$request->user()->id && hash_equals($old->snapshot_hash,$data['token'])
                        && $old->attendance_reference===$ref && $old->last_attended_on===($data['last_attended_on']??null)
                        && (int)$old->verified_approved_units===(int)$data['verified_approved_units']) return;
                    throw new DomainException('Kunci operasi sudah digunakan.');
                }
                if (DB::table('employee_exit_report_confirmations')->where('case_id',$caseId)->exists()) throw new DomainException('Laporan akhir telah disahkan.');
                $snapshot=$service->snapshot($employee,$case);
                if (!hash_equals($service->fingerprint($snapshot),$data['token'])) throw new DomainException('Rekod berubah. Refresh sebelum menyediakan laporan.');
                $service->assertAttendance($employee,$case,$snapshot,$data['last_attended_on']??null,(int)$data['verified_approved_units']);
                $id=DB::table('employee_exit_final_reports')->insertGetId(['case_id'=>$caseId,'prepared_by'=>$request->user()->id,'operation_key'=>$data['key'],
                    'attendance_reference'=>$ref,'last_attended_on'=>$data['last_attended_on']??null,'verified_approved_units'=>$data['verified_approved_units'],
                    'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'snapshot_hash'=>$data['token'],'created_at'=>now()]);
                $this->audit($request,$id,'prepared');
            },3);
        } catch (DomainException $e) { throw ValidationException::withMessages(['attendance_reference'=>$e->getMessage()]); }
        return back()->with('success','Draf laporan akhir direkodkan. Tiada transaksi baki.');
    }

    public function confirm(Request $request,int $caseId,int $report,ExitFinalReportService $service): RedirectResponse
    {
        $data=$request->validate(['reference'=>['required','string','max:120'],'acknowledge'=>['accepted']]);
        try {
            DB::transaction(function () use ($request,$caseId,$report,$service,$data): void {
                [$case,$employee]=$this->scope($request,$caseId);
                $row=DB::table('employee_exit_final_reports')->where('case_id',$caseId)->where('id',$report)->first();
                abort_if($row===null,404);
                abort_if((int)$row->prepared_by===(int)$request->user()->id,403);
                $reference=trim($data['reference']);
                if ($reference==='') throw new DomainException('Rujukan pengesahan diperlukan.');
                $old=DB::table('employee_exit_report_confirmations')->where('case_id',$caseId)->first();
                if ($old!==null) {
                    if ((int)$old->report_id===$report && (int)$old->confirmed_by===(int)$request->user()->id && $old->reference===$reference) return;
                    throw new DomainException('Laporan akhir lain telah disahkan.');
                }
                $snapshot=$service->snapshot($employee,$case);
                if (!hash_equals($row->snapshot_hash,$service->fingerprint($snapshot))) throw new DomainException('Rekod sumber berubah. Sediakan draf laporan baharu.');
                $service->assertAttendance($employee,$case,$snapshot,$row->last_attended_on,(int)$row->verified_approved_units);
                DB::table('employee_exit_report_confirmations')->insert(['report_id'=>$report,'case_id'=>$caseId,'confirmed_by'=>$request->user()->id,'reference'=>$reference,'created_at'=>now()]);
                $this->audit($request,$report,'confirmed');
            },3);
        } catch (DomainException $e) { throw ValidationException::withMessages(['reference'=>$e->getMessage()]); }
        return back()->with('success','Laporan hari baki disahkan HR. Tiada bayaran atau transaksi baki dibuat.');
    }

    private function audit(Request $request,int $report,string $action): void
    {
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$request->user()->id,'action_code'=>'hr.employee.exit_report.'.$action,
            'target_ref'=>'exit_report:'.$report,'outcome'=>'SUCCESS','metadata'=>['source'=>'employee_exit_ui','changed_fields'=>['exit_final_report']]]);
    }
}
