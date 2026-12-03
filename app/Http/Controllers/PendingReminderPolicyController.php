<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PendingReminderPolicyController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->status === 'ACTIVE' && $request->user()->can('leave.policy.manage')
            && $request->user()->can('leave.entitlement.confirm'), 403);
        $data = $request->validate([
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'day_basis' => ['required', 'in:CALENDAR,WORKING'],
            'first_days' => ['required', 'integer', 'min:1', 'max:365'],
            'repeat_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'max_notices' => ['required', 'integer', 'min:1', 'max:100'],
            'reference' => ['required', 'string', 'max:120'],
            'acknowledge' => ['accepted'],
        ]);
        $reference = trim($data['reference']);
        if ($data['effective_from'] < now('Asia/Kuala_Lumpur')->toDateString() || $reference === ''
            || ((int) $data['max_notices'] > 1 && empty($data['repeat_days']))
            || ((int) $data['max_notices'] === 1 && ! empty($data['repeat_days']))) {
            throw ValidationException::withMessages(['reference' => 'Tarikh kuat kuasa, rujukan dan aturan ulang mesti konsisten.']);
        }
        DB::transaction(function () use ($request, $data, $reference): void {
            abort_if(DB::table('leave_working_schedule_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $latest = DB::table('leave_pending_reminder_policies')->max('effective_from');
            if ($latest !== null && $data['effective_from'] <= $latest) {
                throw ValidationException::withMessages(['effective_from' => 'Versi baharu mesti selepas tarikh versi terakhir.']);
            }
            $id = DB::table('leave_pending_reminder_policies')->insertGetId([
                'effective_from' => $data['effective_from'], 'day_basis' => $data['day_basis'],
                'first_days' => $data['first_days'], 'repeat_days' => $data['repeat_days'] ?? null,
                'max_notices' => $data['max_notices'], 'reference' => $reference,
                'activated_by' => $request->user()->id, 'created_at' => now('Asia/Kuala_Lumpur'),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->id,
                'action_code' => 'leave.pending_reminder.policy_configured', 'target_ref' => 'pending_reminder_policy:'.$id,
                'outcome' => 'SUCCESS', 'metadata' => ['source' => 'pending_reminder_ui', 'changed_fields' => ['pending_reminder_policy']],
            ]);
        }, 3);
        return back()->with('success', 'Konfigurasi peringatan pembangunan disimpan dengan rujukan HR.');
    }
}
