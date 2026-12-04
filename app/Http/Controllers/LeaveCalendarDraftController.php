<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\Leave\ConfirmedVersionLookup;
use App\Services\Leave\VersionPeriodOverlap;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LeaveCalendarDraftController extends Controller
{
    public function index(Request $request, VersionPeriodOverlap $overlap): Response
    {
        return Inertia::render('leave/CalendarDrafts', [
            'access' => AnnualLeaveWorkflowController::capabilities($request->user()),
            'versions' => $overlap->annotate(DB::table('leave_calendar_versions')->orderByDesc('effective_from')->orderByDesc('id')
                ->select(['id', 'label', 'effective_from', 'effective_to', 'confirmed_at', 'confirmed_by', 'cancelled_at', 'cancelled_by'])
                ->selectSub(DB::table('leave_calendar_supersessions')->whereColumn('source_version_id', 'leave_calendar_versions.id')->select('replacement_version_id'), 'superseded_by')->get()),
            'days' => DB::table('leave_calendar_days')->orderBy('date')->get(['id', 'calendar_version_id', 'date', 'name', 'kind', 'original_day_id', 'cancelled_at', 'cancelled_by']),
            'canSimulate' => $request->user()->can('leave.policy.manage'),
            'canViewImpact' => $request->user()->can('leave.reports.view'),
            'selectedVersionId' => $request->integer('version') ?: null,
            'history' => DB::table('leave_calendar_day_history')->orderByDesc('id')->get(['id', 'calendar_day_id', 'previous_date', 'previous_name', 'created_at']),
        ]);
    }

    /** Copy a confirmed baseline without altering it or activating the amendment. */
    public function createAmendment(Request $request, int $versionId): RedirectResponse
    {
        $newId = DB::transaction(function () use ($request, $versionId): int {
            abort_if(DB::table('leave_calendar_confirmation_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $source = DB::table('leave_calendar_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($source === null, 404);
            if ($source->confirmed_at === null || $source->confirmed_by === null || $source->cancelled_at !== null
                || $source->cancelled_by !== null || $source->effective_to === null
                || DB::table('leave_calendar_supersessions')->where('source_version_id', $versionId)->exists()) {
                throw ValidationException::withMessages(['amendment' => 'Pilih versi disahkan dengan tempoh lengkap.']);
            }
            // Avoid duplicate active amendment drafts for this exact period.
            if (DB::table('leave_calendar_versions')->where('effective_from', $source->effective_from)
                ->where('effective_to', $source->effective_to)->whereNull('confirmed_at')->whereNull('confirmed_by')
                ->whereNull('cancelled_at')->whereNull('cancelled_by')->exists()) {
                throw ValidationException::withMessages(['amendment' => 'Draf aktif untuk tempoh ini sudah wujud. Gunakan draf tersebut.']);
            }
            $days = DB::table('leave_calendar_days')->where('calendar_version_id', $versionId)
                ->orderBy('id')->get();
            $id = DB::table('leave_calendar_versions')->insertGetId([
                'label' => mb_substr('Pindaan · '.$source->label, 0, 255),
                'effective_from' => $source->effective_from, 'effective_to' => $source->effective_to,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $map = [];
            foreach (['holiday', 'replacement'] as $kind) {
                foreach ($days as $day) {
                    if ($day->kind !== $kind) {
                        continue;
                    }
                    if (($day->cancelled_at === null) !== ($day->cancelled_by === null)) {
                        throw ValidationException::withMessages(['amendment' => 'Status tarikh asal tidak konsisten.']);
                    }
                    if ($day->cancelled_at !== null) {
                        continue;
                    }
                    $original = $kind === 'replacement' ? ($map[(int) $day->original_day_id] ?? null) : null;
                    if (($kind === 'replacement' && $original === null) || ($kind === 'holiday' && $day->original_day_id !== null)) {
                        throw ValidationException::withMessages(['amendment' => 'Pautan cuti gantian asal tidak konsisten.']);
                    }
                    $map[(int) $day->id] = DB::table('leave_calendar_days')->insertGetId([
                        'calendar_version_id' => $id, 'date' => $day->date, 'name' => $day->name,
                        'kind' => $kind, 'original_day_id' => $original, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            DB::table('leave_calendar_amendment_lineage')->insert([
                'draft_version_id' => $id, 'source_version_id' => $versionId,
                'created_by' => $request->user()->getKey(), 'created_at' => now(),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->getKey(),
                'action_code' => 'leave.calendar.amendment_drafted', 'target_ref' => 'calendar_version:'.$id,
                'outcome' => 'SUCCESS', 'metadata' => [
                    'source' => 'calendar_draft_ui',
                    'correlation_id' => 'calendar_version:'.$versionId,
                    'changed_fields' => ['calendar_version', 'calendar_days'],
                ],
            ]);

            return $id;
        }, 3);

        return to_route('leave.calendar.drafts.index', ['version' => $newId])->with('success', 'Draf pindaan dicipta. Kalendar asal kekal berkuat kuasa.');
    }

    public function activateAmendment(Request $request, int $versionId, \App\Services\Leave\CalendarAmendmentActivation $activation): RedirectResponse
    {
        abort_unless($request->user()->status === 'ACTIVE' && $request->user()->can('leave.calendar.manage')
            && $request->user()->can('leave.reports.view'), 403);
        $data = $request->validate([
            'preview_token' => ['required', 'string', 'size:64'],
            'acknowledge' => ['accepted'],
            'reference' => ['required', 'string', 'max:100'],
            'el_findings' => ['sometimes', 'array', 'max:2000'],
            'el_findings.*.key' => ['required','string','max:80','distinct'],
            'el_findings.*.finding' => ['required','in:NOT_USED,ABSENCE_CONFIRMED'],
            'el_findings.*.evidence_reference' => ['required','string','max:120'],
        ]);
        try {
            $activation->activate($versionId, (int) $request->user()->getKey(), $data['preview_token'], trim($data['reference']), $data['el_findings'] ?? []);
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['preview_token' => $exception->getMessage()]);
        }

        return to_route('leave.calendar.drafts.index', ['version' => $versionId])->with('success', 'Pindaan kalendar diaktifkan. Versi asal dikekalkan sebagai sejarah.');
    }

    public function impact(Request $request, int $versionId, \App\Services\Leave\CalendarImpactPreview $preview): JsonResponse
    {
        abort_unless($request->user()->status === 'ACTIVE' && $request->user()->can('leave.calendar.manage'), 403);
        // Calendar administration alone does not authorize reading individual staff requests.
        abort_unless($request->user()->can('leave.reports.view'), 403);
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        $result = $preview->forDraft($versionId, (int) ($data['page'] ?? 1));

        return response()->json($result, headers: ['Cache-Control' => 'private, no-store']);
    }

    public function reviewCases(Request $request, int $versionId, \App\Services\Leave\CalendarReviewReconciliation $review): JsonResponse
    {
        abort_unless($request->user()->status === 'ACTIVE' && $request->user()->can('leave.calendar.manage')
            && $request->user()->can('leave.reports.view'), 403);
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        return response()->json($review->listing($versionId, (int) $request->user()->id, (int) ($data['page'] ?? 1)),
            headers: ['Cache-Control' => 'private, no-store']);
    }

    public function recordReview(Request $request, int $versionId, int $caseId, \App\Services\Leave\CalendarReviewReconciliation $review): RedirectResponse
    {
        abort_unless($request->user()->status === 'ACTIVE' && $request->user()->can('leave.calendar.manage')
            && $request->user()->can('leave.reports.view'), 403);
        $data = $request->validate([
            'action' => ['required', 'in:REFER,CLOSE_TERMINAL,RETAIN_ORIGINAL,VERIFY_USAGE,RESOLVE_USAGE'],
            'preview_token' => ['required_if:action,RESOLVE_USAGE', 'nullable', 'string', 'size:64'],
            'findings' => ['required_if:action,VERIFY_USAGE', 'array', 'max:732'],
            'findings.*.slot_id' => ['required', 'integer', 'min:1', 'distinct'],
            'findings.*.finding' => ['required', 'in:USED,NOT_USED,UNCONFIRMED'],
            'findings.*.evidence_reference' => ['required', 'string', 'max:120'],
            'reference' => ['required', 'string', 'max:120'],
            'note' => ['required', 'string', 'max:1000'],
            'operation_key' => ['required', 'uuid'],
        ]);
        try {
            $review->record($versionId, $caseId, (int) $request->user()->id, $data);
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['action' => $exception->getMessage()]);
        }
        return back()->with('success', 'Tindakan semakan kalendar direkodkan.');
    }

    public function storeVersion(Request $request): RedirectResponse
    {
        $request->merge(['label' => is_string($request->input('label')) ? trim($request->input('label')) : $request->input('label')]);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:255'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        DB::transaction(function () use ($request, $data): void {
            $id = DB::table('leave_calendar_versions')->insertGetId([
                ...$data, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($request, 'leave.calendar.draft_created', 'calendar_version:'.$id, ['calendar_version']);
        });

        return to_route('leave.calendar.drafts.index')->with('success', 'Draf kalendar ditambah.');
    }

    public function storeDay(Request $request, int $versionId): RedirectResponse
    {
        $request->merge(['name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name')]);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::in(['holiday', 'replacement'])],
            'original_day_id' => ['nullable', 'integer'],
        ]);
        try {
            DB::transaction(function () use ($request, $versionId, $data): void {
                $version = DB::table('leave_calendar_versions')->where('id', $versionId)->lockForUpdate()->first();
                abort_if($version === null, 404);
                if ($version->confirmed_at !== null || $version->confirmed_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null) {
                    throw ValidationException::withMessages(['date' => 'Kalendar yang disahkan tidak boleh diubah.']);
                }
                if ($data['date'] < $version->effective_from || ($version->effective_to !== null && $data['date'] > $version->effective_to)) {
                    throw ValidationException::withMessages(['date' => 'Tarikh di luar tempoh versi kalendar.']);
                }
                if (($data['kind'] === 'replacement') !== isset($data['original_day_id'])) {
                    throw ValidationException::withMessages(['original_day_id' => 'Cuti gantian memerlukan cuti umum asal.']);
                }
                if (isset($data['original_day_id'])) {
                    $original = DB::table('leave_calendar_days')->where('id', $data['original_day_id'])->where('calendar_version_id', $versionId)->where('kind', 'holiday')->whereNull('cancelled_at')->whereNull('cancelled_by')->first();
                    if (! $original || $original->date === $data['date']) {
                        throw ValidationException::withMessages(['original_day_id' => 'Pilih cuti umum asal yang sah dalam versi ini.']);
                    }
                }
                $id = DB::table('leave_calendar_days')->insertGetId([
                    'calendar_version_id' => $versionId, 'date' => $data['date'], 'name' => $data['name'], 'kind' => $data['kind'],
                    'original_day_id' => $data['original_day_id'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit($request, 'leave.calendar.day_drafted', 'calendar_day:'.$id, ['calendar_day']);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['date' => 'Tarikh telah wujud dalam versi ini.']);
        }

        return to_route('leave.calendar.drafts.index')->with('success', 'Tarikh ditambah ke draf.');
    }

    public function updateDay(Request $request, int $versionId, int $dayId): RedirectResponse
    {
        $request->merge(['name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name')]);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'name' => ['required', 'string', 'max:255']]);
        try {
            DB::transaction(function () use ($request, $versionId, $dayId, $data): void {
                $version = DB::table('leave_calendar_versions')->where('id', $versionId)->lockForUpdate()->first();
                abort_if($version === null, 404);
                if ($version->confirmed_at !== null || $version->confirmed_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null) {
                    throw ValidationException::withMessages(['date' => 'Kalendar yang disahkan tidak boleh diubah.']);
                }
                $day = DB::table('leave_calendar_days')->where('calendar_version_id', $versionId)->where('id', $dayId)->lockForUpdate()->first();
                abort_if($day === null, 404);
                if ($day->cancelled_at !== null || $day->cancelled_by !== null) {
                    throw ValidationException::withMessages(['date' => 'Pulihkan tarikh sebelum menyunting.']);
                }
                if ($data['date'] < $version->effective_from || ($version->effective_to !== null && $data['date'] > $version->effective_to)) {
                    throw ValidationException::withMessages(['date' => 'Tarikh di luar tempoh versi kalendar.']);
                }
                if ($day->kind === 'replacement' && DB::table('leave_calendar_days')->where('id', $day->original_day_id)->where('calendar_version_id', $versionId)->where('date', $data['date'])->exists()) {
                    throw ValidationException::withMessages(['date' => 'Tarikh gantian tidak boleh sama dengan cuti asal.']);
                }
                if ($day->date === $data['date'] && $day->name === $data['name']) {
                    return;
                }
                DB::table('leave_calendar_day_history')->insert([
                    'calendar_day_id' => $dayId, 'previous_date' => $day->date, 'previous_name' => $day->name,
                    'actor_id' => $request->user()->getKey(), 'created_at' => now(),
                ]);
                DB::table('leave_calendar_days')->where('id', $dayId)->update([...$data, 'updated_at' => now()]);
                $this->audit($request, 'leave.calendar.day_updated', 'calendar_day:'.$dayId, ['calendar_day']);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['date' => 'Tarikh telah wujud dalam versi ini.']);
        }

        return to_route('leave.calendar.drafts.index')->with('success', 'Tarikh draf dikemas kini.');
    }

    public function setDayCancellation(Request $request, int $versionId, int $dayId): RedirectResponse
    {
        $data = $request->validate(['cancelled' => ['required', 'boolean']]);
        $cancelled = (bool) $data['cancelled'];
        DB::transaction(function () use ($request, $versionId, $dayId, $cancelled): void {
            $version = DB::table('leave_calendar_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($version === null, 404);
            if ($version->confirmed_at !== null || $version->confirmed_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null) {
                throw ValidationException::withMessages(['cancelled' => 'Kalendar yang disahkan tidak boleh diubah.']);
            }
            $day = DB::table('leave_calendar_days')->where('calendar_version_id', $versionId)->where('id', $dayId)->lockForUpdate()->first();
            abort_if($day === null, 404);
            $isCancelled = $day->cancelled_at !== null || $day->cancelled_by !== null;
            if ($isCancelled === $cancelled) {
                throw ValidationException::withMessages(['cancelled' => 'Status tarikh ini telah berubah.']);
            }
            if ($cancelled && DB::table('leave_calendar_days')->where('calendar_version_id', $versionId)->where('original_day_id', $dayId)->whereNull('cancelled_at')->whereNull('cancelled_by')->exists()) {
                throw ValidationException::withMessages(['cancelled' => 'Batalkan cuti gantian yang berkaitan terlebih dahulu.']);
            }
            if (! $cancelled && $day->kind === 'replacement') {
                $original = DB::table('leave_calendar_days')->where('id', $day->original_day_id)->where('calendar_version_id', $versionId)->where('kind', 'holiday')->whereNull('cancelled_at')->whereNull('cancelled_by')->first();
                if (! $original) {
                    throw ValidationException::withMessages(['cancelled' => 'Pulihkan cuti umum asal terlebih dahulu.']);
                }
            }
            DB::table('leave_calendar_days')->where('id', $dayId)->update([
                'cancelled_at' => $cancelled ? now() : null, 'cancelled_by' => $cancelled ? $request->user()->getKey() : null,
                'updated_at' => now(),
            ]);
            $this->audit($request, $cancelled ? 'leave.calendar.day_cancelled' : 'leave.calendar.day_restored', 'calendar_day:'.$dayId, ['calendar_day']);
        }, 3);

        return to_route('leave.calendar.drafts.index')->with('success', 'Status tarikh draf dikemas kini.');
    }

    public function setVersionCancellation(Request $request, int $versionId): RedirectResponse
    {
        $data = $request->validate(['cancelled' => ['required', 'boolean']]);
        $cancelled = (bool) $data['cancelled'];
        DB::transaction(function () use ($request, $versionId, $cancelled): void {
            $version = DB::table('leave_calendar_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($version === null, 404);
            if ($version->confirmed_at !== null || $version->confirmed_by !== null) {
                throw ValidationException::withMessages(['cancelled' => 'Versi yang disahkan tidak boleh diubah.']);
            }
            $isCancelled = $version->cancelled_at !== null || $version->cancelled_by !== null;
            if ($isCancelled === $cancelled) {
                throw ValidationException::withMessages(['cancelled' => 'Status versi ini telah berubah.']);
            }
            DB::table('leave_calendar_versions')->where('id', $versionId)->update([
                'cancelled_at' => $cancelled ? now() : null, 'cancelled_by' => $cancelled ? $request->user()->getKey() : null,
                'updated_at' => now(),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->getKey(),
                'action_code' => $cancelled ? 'leave.calendar.version_cancelled' : 'leave.calendar.version_restored',
                'target_ref' => 'calendar_version:'.$versionId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'calendar_draft_ui', 'changed_fields' => ['calendar_version']],
            ]);
        }, 3);

        return to_route('leave.calendar.drafts.index')->with('success', 'Status draf dikemas kini.');
    }

    public function confirmSimulation(Request $request, int $versionId, ConfirmedVersionLookup $lookup): RedirectResponse
    {
        $request->validate(['acknowledge_complete' => ['accepted']]);
        abort_unless(Schema::hasTable('leave_calendar_usage_snapshots'), 503);
        DB::transaction(function () use ($request, $versionId, $lookup): void {
            abort_if(DB::table('leave_calendar_confirmation_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $version = DB::table('leave_calendar_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($version === null, 404);
            if ($version->confirmed_at !== null || $version->confirmed_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null || $version->effective_to === null || $version->effective_to < $version->effective_from) {
                throw ValidationException::withMessages(['acknowledge_complete' => 'Pilih draf aktif dengan tempoh mula dan tamat yang sah.']);
            }
            $this->assertCalendarChangeDoesNotAffectActiveRequests($version->effective_from, $version->effective_to);
            $others = DB::table('leave_calendar_versions')->where('id', '!=', $versionId)
                ->where('effective_from', '<=', $version->effective_to)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $version->effective_from))->get();
            foreach ($others as $other) {
                if (($other->confirmed_at === null) !== ($other->confirmed_by === null)
                    || ($other->cancelled_at === null) !== ($other->cancelled_by === null)
                    || ($other->confirmed_at !== null && $other->cancelled_at !== null)
                    || $other->confirmed_at !== null) {
                    throw ValidationException::withMessages(['acknowledge_complete' => 'Tempoh bertindih dengan versi disahkan atau tidak konsisten.']);
                }
            }
            DB::table('leave_calendar_versions')->where('id', $versionId)->update([
                'confirmed_by' => $request->user()->getKey(), 'confirmed_at' => now(), 'updated_at' => now(),
            ]);
            try {
                $lookup->calendarFor($version->effective_from);
            } catch (\RuntimeException) {
                throw ValidationException::withMessages(['acknowledge_complete' => 'Kalendar tidak konsisten dan tidak boleh disahkan.']);
            }
            $this->audit($request, 'leave.calendar.simulation_confirmed', 'calendar_version:'.$versionId, ['calendar_version']);
        }, 3);

        return to_route('leave.calendar.drafts.index')->with('success', 'Kalendar sintetik disahkan untuk simulasi tempatan sahaja.');
    }

    private function assertCalendarChangeDoesNotAffectActiveRequests(string $from, string $to): void
    {
        if (! Schema::hasTable('leave_calendar_usage_snapshots')
            || ! Schema::hasTable('leave_employee_history_markers')
            || ! Schema::hasTable('leave_requests')) {
            throw ValidationException::withMessages(['acknowledge_complete' => 'Pengesahan ditangguhkan kerana rekod kesan kalendar tidak lengkap.']);
        }

        $requestKeys = DB::table('leave_calendar_usage_snapshots as snapshots')
            ->join('leave_employee_history_markers as markers', 'markers.id', '=', 'snapshots.history_marker_id')
            ->whereBetween('snapshots.leave_date', [$from, $to])
            ->orderBy('markers.request_key')
            ->pluck('markers.request_key')
            ->unique()
            ->values();

        if ($requestKeys->isEmpty()) {
            return;
        }

        $requests = DB::table('leave_requests')->whereIn('request_key', $requestKeys)
            ->orderBy('id')->lockForUpdate()->get(['request_key', 'status'])->keyBy('request_key');

        foreach ($requestKeys as $requestKey) {
            $request = $requests->get($requestKey);
            if ($request === null || ! in_array($request->status, ['REJECTED', 'CANCELLED'], true)) {
                throw ValidationException::withMessages(['acknowledge_complete' => 'Pengesahan ditangguhkan kerana permohonan yang terjejas masih aktif atau status sejarahnya tidak dapat disahkan.']);
            }
        }
    }

    /** @param list<string> $fields */
    private function audit(Request $request, string $action, string $target, array $fields): void
    {
        AuditEvent::query()->create([
            'occurred_at' => now(), 'actor_id' => $request->user()->getKey(), 'action_code' => $action,
            'target_ref' => $target, 'outcome' => 'SUCCESS', 'metadata' => ['source' => 'calendar_draft_ui', 'changed_fields' => $fields],
        ]);
    }
}
