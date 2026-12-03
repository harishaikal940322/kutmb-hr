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
            ->leftJoin('employee_exit_confirmations as conf','conf.case_id','=','c.id')
            ->orderByDesc('c.id')->paginate(15,['c.id','c.exit_type','c.official_end','e.display_name','e.employee_no','conf.created_at as confirmed_at'],'page')->withQueryString();
        $employees = $canPrepare ? (clone $base)->whereNotNull('e.service_end')
            ->whereNotExists(fn ($q)=>$q->from('employee_exit_cases as c')->whereColumn('c.employee_id','e.id')->whereColumn('c.official_end','e.service_end'))
            ->orderBy('e.display_name')->orderBy('e.id')->paginate(15,['e.id','e.display_name','e.employee_no','e.service_end'],'employee_page')->withQueryString() : null;
        return Inertia::render('employees/ExitIndex',['cases'=>$cases,'employees'=>$employees,'q'=>$q,'canPrepare'=>$canPrepare]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeView($request);
        $data = $request->validate(['employee'=>['required','integer','min:1'],'expected_end'=>['required','date_format:Y-m-d'],'exit_type'=>['required','in:RESIGNATION,RETIREMENT,CONTRACT_END'],
            'notice_received_on'=>['nullable','date_format:Y-m-d','required_if:exit_type,RESIGNATION'],'reference'=>['required','string','max:120']]);
        $reference = trim($data['reference']);
        if ($reference === '') throw ValidationException::withMessages(['reference'=>'Rujukan dokumen rasmi diperlukan.']);
        $id = DB::transaction(function () use ($request,$data,$reference): int {
            $employee = DB::table('employees')->where('id',$data['employee'])->lockForUpdate()->first();
            abort_if($employee === null || (int) $employee->user_id === (int) $request->user()->id,404);
            $end = $employee->service_end;
            if ($end !== $data['expected_end']) throw ValidationException::withMessages(['employee'=>'Tarikh tamat profil berubah. Refresh dan pilih pekerja semula.']);
            $notice = $data['notice_received_on'] ?? null;
            if ($end === null || ($data['exit_type'] === 'RESIGNATION' && ($notice === null || $notice > $end || $notice > now('Asia/Kuala_Lumpur')->toDateString()))
                || ($data['exit_type'] !== 'RESIGNATION' && $notice !== null)
                || ($data['exit_type'] === 'RETIREMENT' && CarbonImmutable::parse($end)->endOfMonth()->toDateString() !== $end)) {
                throw ValidationException::withMessages(['employee'=>'Tarikh tamat rasmi, tarikh notis atau akhir bulan persaraan tidak sepadan.']);
            }
            $existing = DB::table('employee_exit_cases')->where('employee_id',$employee->id)->where('official_end',$end)->first();
            if ($existing !== null) {
                if ($existing->exit_type === $data['exit_type'] && $existing->notice_received_on === $notice && $existing->reference === $reference) return (int) $existing->id;
                throw ValidationException::withMessages(['employee'=>'Kes dengan tarikh ini telah wujud. Semak rekod asal.']);
            }
            $id = DB::table('employee_exit_cases')->insertGetId(['employee_id'=>$employee->id,'exit_type'=>$data['exit_type'],
                'notice_received_on'=>$notice,'official_end'=>$end,'reference'=>$reference,'created_by'=>$request->user()->id,'created_at'=>now()]);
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
            $reason=$confirmation!==null?'Tarikh rasmi sudah disahkan.':($employee->service_end!==$case->official_end?'Tarikh dalam profil telah berubah.':((int) $case->created_by===(int) $request->user()->id?'Pegawai HR lain perlu mengesahkan.':null));
            return ['caseRecord'=>['id'=>$case->id,'employee_id'=>$employee->id,'display_name'=>$employee->display_name,'employee_no'=>$employee->employee_no,
                'exit_type'=>$case->exit_type,'official_end'=>$case->official_end,'notice_received_on'=>$case->notice_received_on,'reference'=>$case->reference,
                'confirmed_at'=>$confirmation->created_at??null,'confirmation_reference'=>$confirmation->reference??null],
                'canConfirm'=>$request->user()->can('leave.settlement.confirm'),'confirmReason'=>$reason,
                'plan'=>$confirmation!==null?$planner->preview($employee,$case):null];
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
            $case=DB::table('employee_exit_cases')->where('id',$caseId)->first();
            abort_if($case===null,404);
            $employee=DB::table('employees')->where('id',$case->employee_id)->lockForUpdate()->first();
            abort_if($employee===null || (int) $employee->user_id===(int) $request->user()->id || (int) $case->created_by===(int) $request->user()->id,403);
            if ($employee->service_end!==$case->official_end) throw ValidationException::withMessages(['reference'=>'Tarikh rasmi dalam profil berubah. Jangan sahkan rekod lama.']);
            $old=DB::table('employee_exit_confirmations')->where('case_id',$caseId)->first();
            if ($old!==null) {
                if ((int) $old->confirmed_by===(int) $request->user()->id && $old->reference===$reference) return;
                throw ValidationException::withMessages(['reference'=>'Kes sudah disahkan.']);
            }
            DB::table('employee_exit_confirmations')->insert(['case_id'=>$caseId,'confirmed_by'=>$request->user()->id,'reference'=>$reference,'created_at'=>now()]);
            $this->audit($request,$caseId,'confirmed');
        },3);
        return back()->with('success','Tarikh rasmi disahkan. Baki cuti belum berubah.');
    }

    private function audit(Request $request,int $id,string $event): void
    {
        AuditEvent::query()->create(['occurred_at'=>now(),'actor_id'=>$request->user()->id,'action_code'=>'hr.employee.exit.'.$event,
            'target_ref'=>'employee_exit_case:'.$id,'outcome'=>'SUCCESS','metadata'=>['source'=>'employee_exit_ui','changed_fields'=>['exit_case']]]);
    }
}
