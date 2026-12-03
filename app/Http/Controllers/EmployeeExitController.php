<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\Leave\ExitLeavePlanner;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeExitController extends Controller
{
    private function authorizeView(Request $request): void
    {
        abort_unless(DB::getDatabaseName() === 'kutmb_hr_dev' && $request->user()->status === 'ACTIVE'
            && ($request->user()->can('leave.settlement.prepare') || $request->user()->can('leave.settlement.confirm')), 403);
    }

    public function index(Request $request): Response
    {
        $this->authorizeView($request);
        $q = trim($request->validate(['q'=>['nullable','string','max:100']])['q'] ?? '');
        $actor = $request->user()->id;
        $canPrepare = $request->user()->can('leave.settlement.prepare');
        $base = DB::table('employees as e')->where(fn ($q)=>$q->whereNull('e.user_id')->orWhere('e.user_id','<>',$actor))
            ->when($q !== '',fn ($query)=>$query->where(fn ($query)=>$query->where('e.display_name','like','%'.$q.'%')->orWhere('e.employee_no','like','%'.$q.'%')));
        $cases = (clone $base)->join('employee_exit_cases as c','c.employee_id','=','e.id')
            ->leftJoin('employee_exit_confirmations as conf','conf.case_id','=','c.id')->leftJoin('employee_exit_case_retirements as retired','retired.case_id','=','c.id')
            ->orderByDesc('c.id')->paginate(15,['c.id','c.exit_type','c.official_end','e.display_name','e.employee_no','conf.created_at as confirmed_at','retired.action as retired_action'],'page')->withQueryString();
        $employees = $canPrepare ? (clone $base)->where('e.service_start','<=',now('Asia/Kuala_Lumpur')->toDateString())
            ->whereNotExists(fn ($q)=>$q->from('employee_exit_cases as c')->whereColumn('c.employee_id','e.id')->whereNotExists(fn ($sub)=>$sub->from('employee_exit_case_retirements as retired')->whereColumn('retired.case_id','c.id')))
            ->orderBy('e.display_name')->orderBy('e.id')->paginate(15,['e.id','e.display_name','e.employee_no','e.service_end','e.service_start','e.confirmation_date'],'employee_page')->withQueryString() : null;
        return Inertia::render('employees/ExitIndex',['cases'=>$cases,'employees'=>$employees,'q'=>$q,'canPrepare'=>$canPrepare,'today'=>now('Asia/Kuala_Lumpur')->toDateString()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeView($request);
        $data = $request->validate(['employee'=>['required','integer','min:1'],'expected_end'=>['present','nullable','date_format:Y-m-d'],'official_end'=>['required','date_format:Y-m-d'],'exit_type'=>['required','in:RESIGNATION,RETIREMENT,CONTRACT_END'],
            'notice_received_on'=>['nullable','date_format:Y-m-d','required_if:exit_type,RESIGNATION'],'reference'=>['required','string','max:120'],'retrospective_reason'=>['nullable','string','max:1000']]);
        $reference = trim($data['reference']);
        if ($reference === '') throw ValidationException::withMessages(['reference'=>'Rujukan dokumen rasmi diperlukan.']);
        $id = DB::transaction(function () use ($request,$data,$reference): int {
            $employee = DB::table('employees')->where('id',$data['employee'])->lockForUpdate()->first();
            abort_if($employee === null || (int) $employee->user_id === (int) $request->user()->id,404);
            $end = $data['official_end'];
            if ($employee->service_end !== ($data['expected_end'] ?? null)) throw ValidationException::withMessages(['employee'=>'Tarikh tamat profil berubah. Refresh dan pilih pekerja semula.']);
            if ($employee->service_end !== null && $end !== $employee->service_end) throw ValidationException::withMessages(['official_end'=>'Profil sudah mempunyai tarikh tamat. Pindaan tarikh rasmi memerlukan semakan HR.']);
            $today=now('Asia/Kuala_Lumpur')->toDateString();
            $retro=$end<$today;
            $retroReason=trim($data['retrospective_reason']??'');
            if ($employee->service_start > $today) {
                throw ValidationException::withMessages(['official_end'=>'Pekerja belum mula berkhidmat.']);
            }
            if ($retro && $retroReason==='') {
                throw ValidationException::withMessages(['retrospective_reason'=>'Nyatakan sebab tarikh tamat retrospektif untuk semakan HR.']);
            }
            if ($end < $employee->service_start || ($employee->confirmation_date !== null && $end < $employee->confirmation_date)) {
                throw ValidationException::withMessages(['official_end'=>'Tarikh tamat tidak boleh sebelum tarikh mula atau pengesahan pekerja.']);
            }
            $notice = $data['notice_received_on'] ?? null;
            if ($end === null || ($data['exit_type'] === 'RESIGNATION' && ($notice === null || $notice > $end || $notice > now('Asia/Kuala_Lumpur')->toDateString()))
                || ($data['exit_type'] !== 'RESIGNATION' && $notice !== null)
                || ($data['exit_type'] === 'RETIREMENT' && CarbonImmutable::parse($end)->endOfMonth()->toDateString() !== $end)) {
                throw ValidationException::withMessages(['employee'=>'Tarikh tamat rasmi, tarikh notis atau akhir bulan persaraan tidak sepadan.']);
            }
            $existing = DB::table('employee_exit_cases as c')->where('employee_id',$employee->id)->whereNotExists(fn ($q)=>$q->from('employee_exit_case_retirements as retired')->whereColumn('retired.case_id','c.id'))->first();
            if ($existing !== null) {
                if ($existing->official_end === $end && $existing->exit_type === $data['exit_type'] && $existing->notice_received_on === $notice && $existing->reference === $reference) return (int) $existing->id;
                throw ValidationException::withMessages(['employee'=>'Pekerja sudah mempunyai kes tamat perkhidmatan. Semak rekod asal.']);
            }
            $id = DB::table('employee_exit_cases')->insertGetId(['employee_id'=>$employee->id,'exit_type'=>$data['exit_type'],
                'notice_received_on'=>$notice,'official_end'=>$end,'reference'=>$reference,'created_by'=>$request->user()->id,'created_at'=>now()]);
            DB::table('employee_exit_profile_baselines')->insert(['case_id'=>$id,'service_start'=>$employee->service_start,
                'confirmation_date'=>$employee->confirmation_date,'service_end'=>$employee->service_end,'created_at'=>now()]);
            if ($retro) DB::table('employee_exit_retrospective_evidence')->insert(['case_id'=>$id,'reason'=>$retroReason,'created_at'=>now()]);
            $this->audit($request,$id,'recorded');
            return $id;
        },3);
        return to_route('employees.promotions.exits.show',$id);
    }

    public function show(Request $request,int $caseId,ExitLeavePlanner $planner): Response
    {
        $this->authorizeView($request);
        $props = DB::transaction(function () use ($request,$caseId,$planner): array {
            foreach (['leave_calendar_confirmation_guard','leave_working_schedule_guard'] as $guard) {
                abort_if(DB::table($guard)->where('id',1)->lockForUpdate()->first()===null,503);
            }
            $case = DB::table('employee_exit_cases')->where('id',$caseId)->first();
            abort_if($case===null,404);
            $employee=DB::table('employees')->where('id',$case->employee_id)->lockForUpdate()->first();
            abort_if($employee===null || (int) $employee->user_id===(int) $request->user()->id,404);
            $confirmation=DB::table('employee_exit_confirmations')->where('case_id',$caseId)->first();
            $retired=DB::table('employee_exit_case_retirements')->where('case_id',$caseId)->first();
            $reason=$retired!==null?'Kes ini telah ditutup.':($confirmation!==null?'Tarikh rasmi sudah disahkan.':((int) $case->created_by===(int) $request->user()->id?'Pegawai HR lain perlu mengesahkan.':$this->confirmationBlocker($employee,$case)));
            return ['caseRecord'=>['id'=>$case->id,'employee_id'=>$employee->id,'display_name'=>$employee->display_name,'employee_no'=>$employee->employee_no,
                'exit_type'=>$case->exit_type,'official_end'=>$case->official_end,'profile_end'=>$employee->service_end,'retrospective_reason'=>DB::table('employee_exit_retrospective_evidence')->where('case_id',$caseId)->value('reason'),'notice_received_on'=>$case->notice_received_on,'reference'=>$case->reference,
                'retired_action'=>$retired->action??null,'replacement_case_id'=>$retired->replacement_case_id??null,'confirmed_at'=>$confirmation->created_at??null,'confirmation_reference'=>$confirmation->reference??null],
                'canConfirm'=>$request->user()->can('leave.settlement.confirm'),'confirmReason'=>$reason,
                'plan'=>$confirmation!==null && $retired===null?$planner->preview($employee,$case):null];
        },3);
        return Inertia::render('employees/ExitDetail',$props);
    }

    public function confirm(Request $request,int $caseId): RedirectResponse
    {
        $this->authorizeView($request);
        $data=$request->validate(['reference'=>['required','string','max:120'],'acknowledge'=>['accepted']]);
        $reference=trim($data['reference']);
        if ($reference==='') throw ValidationException::withMessages(['reference'=>'Rujukan pengesahan diperlukan.']);
        DB::transaction(function () use ($request,$caseId,$reference): void {
            foreach (['leave_calendar_confirmation_guard','leave_working_schedule_guard','office_assignment_guard'] as $guard) {
                abort_if(DB::table($guard)->where('id',1)->lockForUpdate()->first()===null,503);
            }
            $case=DB::table('employee_exit_cases')->where('id',$caseId)->first();
            abort_if($case===null,404);
            $employee=DB::table('employees')->where('id',$case->employee_id)->lockForUpdate()->first();
            abort_if($employee===null || (int) $employee->user_id===(int) $request->user()->id || (int) $case->created_by===(int) $request->user()->id,403);
            if (DB::table('employee_exit_case_retirements')->where('case_id',$caseId)->exists()) throw ValidationException::withMessages(['reference'=>'Kes ini telah ditutup.']);
            $old=DB::table('employee_exit_confirmations')->where('case_id',$caseId)->first();
            if ($old!==null) {
                if ((int) $old->confirmed_by===(int) $request->user()->id && $old->reference===$reference) return;
                throw ValidationException::withMessages(['reference'=>'Kes sudah disahkan.']);
            }
            $reason=$this->confirmationBlocker($employee,$case);
            if ($reason!==null) throw ValidationException::withMessages(['reference'=>$reason]);
            if ($employee->service_end!==$case->official_end) {
                DB::table('employees')->where('id',$employee->id)->update(['service_end'=>$case->official_end,'updated_at'=>now()]);
            }
            DB::table('employee_exit_confirmations')->insert(['case_id'=>$caseId,'confirmed_by'=>$request->user()->id,'reference'=>$reference,'created_at'=>now()]);
            $this->audit($request,$caseId,'confirmed');
        },3);
        return back()->with('success','Tarikh rasmi disahkan dan profil pekerja dikemas kini. Baki cuti belum berubah.');
    }

    private function confirmationBlocker(object $employee,object $case): ?string
    {
        $baseline=DB::table('employee_exit_profile_baselines')->where('case_id',$case->id)->first();
        if ($baseline===null ? $employee->service_end!==$case->official_end
            : ($employee->service_start!==$baseline->service_start || $employee->confirmation_date!==$baseline->confirmation_date
                || $employee->service_end!==$baseline->service_end)) {
            return 'Tarikh dalam profil berubah selepas draf. Semakan HR diperlukan.';
        }
        if ($case->official_end < $employee->service_start || ($employee->confirmation_date!==null && $case->official_end < $employee->confirmation_date)) {
            return 'Tarikh tamat tidak sepadan dengan sejarah perkhidmatan.';
        }
        if (DB::table('employee_exit_confirmations as conf')->join('employee_exit_cases as c','c.id','=','conf.case_id')
            ->where('c.employee_id',$employee->id)->where('c.id','<>',$case->id)->whereNotExists(fn ($q)=>$q->from('employee_exit_case_retirements as retired')->whereColumn('retired.case_id','c.id'))->exists()) {
            return 'Pekerja mempunyai kes tamat lain yang disahkan.';
        }
        if (DB::table('employee_assignments')->where('employee_id',$employee->id)
            ->where(fn ($q)=>$q->where('effective_from','>',$case->official_end)->orWhere('effective_to','>',$case->official_end))->exists()) {
            return 'Penempatan selepas tarikh tamat perlu disemak dahulu.';
        }
        if (DB::table('leave_active_slots')->where('employee_id',$employee->id)->whereIn('status',['ACTIVE','COMMITTED'])
            ->where('leave_date','>',$case->official_end)->exists()
            || DB::table('leave_requests as r')->join('leave_request_revisions as rev',fn ($j)=>$j->on('rev.request_id','=','r.id')->on('rev.revision','=','r.current_revision'))
                ->leftJoin('leave_request_range_intents as intent','intent.revision_id','=','rev.id')->where('r.employee_id',$employee->id)
                ->whereNotIn('r.status',['REJECTED','CANCELLED','WITHDRAWN'])->where(fn($q)=>$q->whereNull('intent.revision_id')->orWhere('intent.ends_on','>',$case->official_end))->exists()) {
            return 'Permohonan cuti selepas tarikh tamat perlu diselesaikan dahulu.';
        }
        if ($employee->service_end!==$case->official_end) {
            $year=(int)substr($case->official_end,0,4);
            if (DB::table('leave_annual_year_closes as c')->join('leave_annual_accounts as a','a.id','=','c.annual_account_id')->where('a.employee_id',$employee->id)->where('a.leave_year','>=',$year)->exists()
                || DB::table('leave_annual_accounts as a')->join('leave_ledger_entries as l','l.annual_account_id','=','a.id')->where('a.employee_id',$employee->id)->where('a.leave_year','>',$year)->exists()) {
                return 'Tahun tertutup atau kredit tahun selepas tamat memerlukan rekonsiliasi HR.';
            }
            if (DB::table('leave_exit_settlements')->where('employee_id',$employee->id)->exists() || \App\Services\Leave\ExitPositiveSettlementService::hasLivePayment((int)$employee->id)) {
                return 'Kes penyelesaian telah wujud. Rekonsiliasi dahulu.';
            }
        }
        return null;
    }

    private function audit(Request $request,int $id,string $event): void
    {
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$request->user()->id,'action_code'=>'hr.employee.exit.'.$event,
            'target_ref'=>'employee_exit_case:'.$id,'outcome'=>'SUCCESS','metadata'=>['source'=>'employee_exit_ui','changed_fields'=>['exit_case']]]);
    }
}
