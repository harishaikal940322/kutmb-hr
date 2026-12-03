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
    private function scope(Request $request,int $caseId,bool $allowRetired=false): array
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
        abort_unless(DB::table('employee_exit_confirmations')->where('case_id',$caseId)->exists() && ($allowRetired || !DB::table('employee_exit_case_retirements')->where('case_id',$caseId)->exists()),409);
        return [$case,$employee];
    }

    public function show(Request $request,int $caseId,ExitFinalReportService $service): Response
    {
        $data=DB::transaction(function () use ($request,$caseId,$service): array {
            [$case,$employee]=$this->scope($request,$caseId,true);
            $retired=DB::table('employee_exit_case_retirements')->where('case_id',$caseId)->exists();
            $snapshot=null; $reason=null;
            if ($retired) $reason='Kes telah ditutup. Laporan ini untuk sejarah sahaja.';
            else try { $snapshot=$service->snapshot($employee,$case); } catch (DomainException $e) { $reason=$e->getMessage(); }
            $confirmed=$this->currentConfirmation($caseId);
            $amendable=$confirmed!==null && $snapshot!==null && ! $this->hasSettlement($employee->id);
            $confirmedRow=$confirmed===null?null:DB::table('employee_exit_final_reports')->where('id',$confirmed->report_id)->where('case_id',$caseId)->first();
            $link=$confirmedRow===null?null:DB::table('employee_exit_report_settlements')->where('report_id',$confirmedRow->id)->first();
            $canPrepareSettlement=$request->user()->can('leave.settlement.prepare') && $confirmedRow!==null && $link===null
                && $snapshot!==null && $snapshot['annual_projected']<0 && ! \App\Services\Leave\ExitPositiveSettlementService::hasLivePayment((int)$employee->id) && hash_equals($confirmedRow->snapshot_hash,$service->fingerprint($snapshot));
            $reports=DB::table('employee_exit_final_reports')->where('case_id',$caseId)->orderByDesc('id')->paginate(10)
                ->through(function ($row) use ($service,$snapshot,$confirmed,$request,$amendable,$retired): array {
                    $amendment=DB::table('employee_exit_report_amendments')->where('report_id',$row->id)->first();
                    $historicallyConfirmed=DB::table('employee_exit_report_confirmations')->where('report_id',$row->id)->exists() || DB::table('employee_exit_report_amendment_confirmations')->where('report_id',$row->id)->exists();
                    return ['id'=>$row->id,'created_at'=>$row->created_at,'attendance_reference'=>$row->attendance_reference,
                        'last_attended_on'=>$row->last_attended_on,'verified_approved_units'=>$row->verified_approved_units,
                        'snapshot'=>json_decode($row->snapshot,true,512,JSON_THROW_ON_ERROR),
                        'confirmed'=>$confirmed!==null && (int)$confirmed->report_id===(int)$row->id,'superseded'=>$historicallyConfirmed && (int)$confirmed->report_id!==(int)$row->id,
                        'amendment_reason'=>$amendment->reason??null,'previous_report_id'=>$amendment->previous_report_id??null,
                        'current'=>$snapshot!==null && hash_equals($row->snapshot_hash,$service->fingerprint($snapshot)),
                        'can_confirm'=>!$retired && ($confirmed===null ? $amendment===null : ($amendable && $amendment!==null && (int)$amendment->previous_report_id===(int)$confirmed->report_id)) && $request->user()->can('leave.settlement.confirm') && (int)$row->prepared_by!==(int)$request->user()->id];
                });
            return ['caseId'=>$caseId,'displayName'=>$employee->display_name,'officialEnd'=>$case->official_end,'snapshot'=>$snapshot,
                'token'=>$snapshot===null?null:$service->fingerprint($snapshot),'reason'=>$reason,'reports'=>$reports,
                'retired'=>$retired,'canPrepare'=>!$retired && $request->user()->can('leave.settlement.prepare') && ($confirmed===null || $amendable),'confirmedReportId'=>$confirmed->report_id??null,
                'confirmationReference'=>$confirmed->reference??null,'linkedSettlementId'=>$link->settlement_id??null,
                'canPrepareSettlement'=>$canPrepareSettlement];
        },3);
        return Inertia::render('employees/ExitFinalReport',$data);
    }

    public function prepare(Request $request,int $caseId,ExitFinalReportService $service): RedirectResponse
    {
        $data=$request->validate(['key'=>['required','uuid'],'token'=>['required','string','size:64'],'attendance_reference'=>['required','string','max:120'],
            'last_attended_on'=>['nullable','date_format:Y-m-d'],'verified_approved_units'=>['required','integer','min:0'],'amendment_reason'=>['nullable','string','max:1000'],'previous_report_id'=>['nullable','integer','min:1'],'acknowledge'=>['accepted']]);
        try {
            DB::transaction(function () use ($request,$caseId,$service,$data): void {
                [$case,$employee]=$this->scope($request,$caseId);
                $ref=trim($data['attendance_reference']);
                if ($ref==='') throw new DomainException('Rujukan rekod kehadiran diperlukan.');
                $old=DB::table('employee_exit_final_reports')->where('operation_key',$data['key'])->first();
                if ($old!==null) {
                    if ((int)$old->case_id===$caseId && (int)$old->prepared_by===(int)$request->user()->id && hash_equals($old->snapshot_hash,$data['token'])
                        && $old->attendance_reference===$ref && $old->last_attended_on===($data['last_attended_on']??null)
                        && (int)$old->verified_approved_units===(int)$data['verified_approved_units']) {
                        $amendment=DB::table('employee_exit_report_amendments')->where('report_id',$old->id)->first();
                        if (($amendment===null && empty($data['previous_report_id']) && trim($data['amendment_reason']??'')==='')
                            || ($amendment!==null && (int)$amendment->previous_report_id===(int)($data['previous_report_id']??0)
                                && $amendment->reason===trim($data['amendment_reason']??''))) return;
                    }
                    throw new DomainException('Kunci operasi sudah digunakan.');
                }
                $current=$this->currentConfirmation($caseId);
                $amendmentReason=trim($data['amendment_reason']??'');
                if ($current!==null && ((int)($data['previous_report_id']??0)!==(int)$current->report_id || $amendmentReason==='' || $this->hasSettlement($employee->id))) {
                    throw new DomainException('Pindaan memerlukan sebab, laporan asal yang masih aktif dan tiada kes penyelesaian.');
                }
                if ($current===null && (!empty($data['previous_report_id']) || $amendmentReason!=='')) throw new DomainException('Tiada laporan asal untuk dipinda.');
                $snapshot=$service->snapshot($employee,$case);
                if (!hash_equals($service->fingerprint($snapshot),$data['token'])) throw new DomainException('Rekod berubah. Refresh sebelum menyediakan laporan.');
                $service->assertAttendance($employee,$case,$snapshot,$data['last_attended_on']??null,(int)$data['verified_approved_units']);
                $id=DB::table('employee_exit_final_reports')->insertGetId(['case_id'=>$caseId,'prepared_by'=>$request->user()->id,'operation_key'=>$data['key'],
                    'attendance_reference'=>$ref,'last_attended_on'=>$data['last_attended_on']??null,'verified_approved_units'=>$data['verified_approved_units'],
                    'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'snapshot_hash'=>$data['token'],'created_at'=>now()]);
                if ($current!==null) DB::table('employee_exit_report_amendments')->insert(['report_id'=>$id,'previous_report_id'=>$current->report_id,'reason'=>$amendmentReason,'created_at'=>now()]);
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
                $old=$this->currentConfirmation($caseId);
                if ($old!==null) {
                    if ((int)$old->report_id===$report && (int)$old->confirmed_by===(int)$request->user()->id && $old->reference===$reference) return;
                }
                $amendment=DB::table('employee_exit_report_amendments')->where('report_id',$report)->first();
                if ($old!==null && ($amendment===null || (int)$amendment->previous_report_id!==(int)$old->report_id || $this->hasSettlement($employee->id))) {
                    throw new DomainException('Pindaan tidak lagi sepadan atau penyelesaian telah wujud.');
                }
                if ($old===null && $amendment!==null) throw new DomainException('Laporan asal tidak tersedia.');
                $snapshot=$service->snapshot($employee,$case);
                if (!hash_equals($row->snapshot_hash,$service->fingerprint($snapshot))) throw new DomainException('Rekod sumber berubah. Sediakan draf laporan baharu.');
                $service->assertAttendance($employee,$case,$snapshot,$row->last_attended_on,(int)$row->verified_approved_units);
                if ($old===null) {
                    DB::table('employee_exit_report_confirmations')->insert(['report_id'=>$report,'case_id'=>$caseId,'confirmed_by'=>$request->user()->id,'reference'=>$reference,'created_at'=>now()]);
                } else {
                    DB::table('employee_exit_report_amendment_confirmations')->insert(['report_id'=>$report,'case_id'=>$caseId,'previous_report_id'=>$old->report_id,'confirmed_by'=>$request->user()->id,'reference'=>$reference,'created_at'=>now()]);
                }
                $this->audit($request,$report,'confirmed');
            },3);
        } catch (DomainException $e) { throw ValidationException::withMessages(['reference'=>$e->getMessage()]); }
        return back()->with('success','Laporan hari baki disahkan HR. Tiada bayaran atau transaksi baki dibuat.');
    }

    public function prepareSettlement(Request $request,int $caseId,ExitFinalReportService $service,\App\Services\Leave\LeaveExitSettlementService $settlements): RedirectResponse
    {
        $data=$request->validate(['key'=>['required','uuid'],'reference'=>['required','string','max:120'],'reason'=>['required','string','max:1000'],'acknowledge'=>['accepted']]);
        try {
            DB::transaction(function () use ($request,$caseId,$service,$settlements,$data): void {
                [$case,$employee]=$this->scope($request,$caseId);
                abort_unless($request->user()->can('leave.settlement.prepare'),403);
                $confirmed=$this->currentConfirmation($caseId);
                if ($confirmed===null) throw new DomainException('Laporan akhir belum disahkan.');
                $row=DB::table('employee_exit_final_reports')->where('id',$confirmed->report_id)->where('case_id',$caseId)->first();
                if ($row===null) throw new DomainException('Rekod pengesahan tidak sepadan.');
                $existing=DB::table('employee_exit_report_settlements')->where('report_id',$row->id)->first();
                if ($existing!==null) {
                    $prior=DB::table('leave_exit_settlements')->where('id',$existing->settlement_id)->first();
                    if ($prior!==null && $prior->operation_key===$data['key'] && (int)$prior->prepared_by===(int)$request->user()->id
                        && $prior->evidence_reference===trim($data['reference']) && $prior->reason===trim($data['reason'])) return;
                    throw new DomainException('Laporan ini sudah mempunyai kes penyelesaian.');
                }
                $snapshot=$service->snapshot($employee,$case);
                if ($snapshot['annual_projected']>=0 || !hash_equals($row->snapshot_hash,$service->fingerprint($snapshot))) {
                    throw new DomainException('Tiada defisit AL atau rekod sumber berubah selepas pengesahan. Semakan HR diperlukan.');
                }
                $id=$settlements->prepare((int)$request->user()->id,(int)$employee->id,$data['key'],trim($data['reference']),trim($data['reason']));
                $settlement=DB::table('leave_exit_settlements')->where('id',$id)->first();
                if ($settlement===null || (int)$settlement->annual_account_id!==$snapshot['annual_account_id']
                    || (int)$settlement->tabung_account_id!==$snapshot['tabung_account_id']
                    || (int)$settlement->credited_units!==$snapshot['credited_units']
                    || (int)$settlement->final_entitlement_units!==$snapshot['final_entitlement_units']
                    || (int)$settlement->annual_before!==$snapshot['annual_posted']
                    || (int)$settlement->tabung_before!==$snapshot['tabung_posted']
                    || (int)$settlement->deficit_units!==-$snapshot['annual_projected']
                    || (int)$settlement->offset_units!==$snapshot['offset_units']
                    || (int)$settlement->residual_units!==$snapshot['residual_deficit_units']) {
                    throw new DomainException('Kes penyelesaian tidak sepadan dengan laporan disahkan.');
                }
                $source=json_decode($settlement->snapshot,true,512,JSON_THROW_ON_ERROR);
                if (($source['fifo']??null)!=$snapshot['offset_sources'] || $settlement->exit_date!==$case->official_end) {
                    throw new DomainException('Sumber FIFO atau tarikh rasmi berubah.');
                }
                DB::table('employee_exit_report_settlements')->insert(['report_id'=>$row->id,'settlement_id'=>$id,'linked_by'=>$request->user()->id,'created_at'=>now()]);
                $this->audit($request,(int)$row->id,'settlement_linked');
            },3);
        } catch (DomainException $e) { throw ValidationException::withMessages(['settlement_reference'=>$e->getMessage()]); }
        return back()->with('success','Kes penyelesaian negatif disediakan. Baki belum berubah.');
    }

    private function currentConfirmation(int $caseId): ?object
    {
        return DB::table('employee_exit_report_amendment_confirmations')->where('case_id',$caseId)->orderByDesc('id')->first()
            ?? DB::table('employee_exit_report_confirmations')->where('case_id',$caseId)->first();
    }

    private function hasSettlement(int $employeeId): bool
    {
        return DB::table('leave_exit_settlements')->where('employee_id',$employeeId)->exists() || \App\Services\Leave\ExitPositiveSettlementService::hasLivePayment($employeeId);
    }

    private function audit(Request $request,int $report,string $action): void
    {
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$request->user()->id,'action_code'=>'hr.employee.exit_report.'.$action,
            'target_ref'=>'exit_report:'.$report,'outcome'=>'SUCCESS','metadata'=>['source'=>'employee_exit_ui','changed_fields'=>['exit_final_report']]]);
    }
}
