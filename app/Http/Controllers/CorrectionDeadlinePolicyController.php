<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CorrectionDeadlinePolicyController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'working_days' => ['required', 'integer', 'min:2', 'max:365'],
            'cutoff_time' => ['required', 'date_format:H:i'],
            'reminder_days_before' => ['required', 'integer', 'min:1', 'lt:working_days'],
            'reference' => ['required', 'string', 'max:120'],
        ]);
        $reference = trim($data['reference']);
        if ($reference === '' || strlen($reference) > 120) {
            throw ValidationException::withMessages(['reference' => 'Nyatakan rujukan atau sebab konfigurasi (maksimum 120 bait).']);
        }
        DB::transaction(function () use ($request, $data, $reference): void {
            // Serialize against correction-return calendar snapshots and other configuration writes.
            abort_if(DB::table('leave_working_schedule_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $latest = DB::table('leave_correction_policies')->orderByDesc('effective_from')->first();
            $today = now('Asia/Kuala_Lumpur')->toDateString();
            if ($data['effective_from'] < $today || ($latest !== null && $data['effective_from'] <= $latest->effective_from)) {
                throw ValidationException::withMessages(['effective_from' => 'Tarikh kuat kuasa mesti hari ini atau selepasnya, dan selepas versi terakhir.']);
            }
            $id = DB::table('leave_correction_policies')->insertGetId([
                'effective_from' => $data['effective_from'], 'working_days' => $data['working_days'],
                'cutoff_time' => $data['cutoff_time'].':00', 'reminder_days_before' => $data['reminder_days_before'],
                'reference' => $reference, 'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->id,
                'action_code' => 'leave.correction.policy_proposed', 'target_ref' => 'correction_policy:'.$id,
                'outcome' => 'SUCCESS', 'metadata' => ['source' => 'correction_policy_ui', 'changed_fields' => ['working_days', 'effective_from', 'cutoff_time', 'reminder_days_before']],
            ]);
        }, 3);

        return back()->with('success', 'Versi cadangan tempoh pembetulan direkodkan. Tiada penutupan automatik diaktifkan.');
    }
}
