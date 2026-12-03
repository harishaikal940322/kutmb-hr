<?php

namespace App\Http\Controllers;

use App\Services\Leave\ExitLeavePlanner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class StaffExitPlanningController extends Controller
{
    public function show(Request $request, ExitLeavePlanner $planner): Response
    {
        abort_unless(DB::getDatabaseName() === 'kutmb_hr_dev' && $request->user()->status === 'ACTIVE'
            && $request->user()->can('leave.request.self'), 403);
        $data = DB::transaction(function () use ($request, $planner): array {
            foreach (['leave_calendar_confirmation_guard', 'leave_working_schedule_guard'] as $guard) {
                abort_if(DB::table($guard)->where('id', 1)->lockForUpdate()->first() === null, 503);
            }
            $employees = DB::table('employees')->where('user_id', $request->user()->id)->lockForUpdate()->get();
            abort_unless($employees->count() === 1, 404);
            $employee = $employees->first();
            $today = now('Asia/Kuala_Lumpur')->toDateString();
            abort_if($employee->service_start > $today || $employee->service_end === null || $employee->service_end < $today, 404);
            $case = DB::table('employee_exit_cases as c')->join('employee_exit_confirmations as conf','conf.case_id','=','c.id')
                ->where('c.employee_id',$employee->id)->where('c.official_end',$employee->service_end)->whereNotExists(fn ($q)=>$q->from('employee_exit_case_retirements as retired')->whereColumn('retired.case_id','c.id'))->first(['c.*']);
            abort_if($case === null, 404);
            $plan = $planner->preview($employee,$case);
            unset($plan['settlement_id'], $plan['calendar_versions']);
            return ['officialEnd'=>$case->official_end,'plan'=>$plan];
        },3);
        return Inertia::render('leave/ExitPlanning', [...$data,'access'=>AnnualLeaveWorkflowController::capabilities($request->user())]);
    }
}
