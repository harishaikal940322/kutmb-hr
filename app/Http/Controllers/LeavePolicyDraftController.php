<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\Leave\ConfirmedVersionLookup;
use App\Services\Leave\EntitlementServiceBand;
use DomainException;
use App\Services\Leave\VersionPeriodOverlap;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LeavePolicyDraftController extends Controller
{
    public function index(Request $request, VersionPeriodOverlap $overlap): Response
    {
        $versions = DB::table('leave_policy_versions')->orderByDesc('effective_from')->orderByDesc('id')->get();
        $versions->transform(function ($version) {
            $version->working_weekdays = $version->working_weekdays === null ? null : json_decode($version->working_weekdays, true, 512, JSON_THROW_ON_ERROR);

            return $version;
        });

        $history = DB::table('leave_policy_history')->orderByDesc('id')->get(['id', 'policy_version_id', 'previous_state', 'created_at']);
        $history->transform(function ($entry) {
            $entry->previous_state = json_decode($entry->previous_state, true, 512, JSON_THROW_ON_ERROR);

            return $entry;
        });

        return Inertia::render('leave/PolicyDrafts', [
            'access' => AnnualLeaveWorkflowController::capabilities($request->user()),
            'versions' => $overlap->annotate($versions), 'history' => $history,
            'canConfirmRates' => $request->user()->can('leave.entitlement.confirm'),
            'correctionPolicies' => DB::table('leave_correction_policies as p')->join('users as u', 'u.id', '=', 'p.created_by')
                ->orderByDesc('p.effective_from')->paginate(10, ['p.id', 'p.effective_from', 'p.working_days', 'p.cutoff_time', 'p.reminder_days_before', 'p.reference', 'p.created_at', 'p.activated_at', 'p.activation_reference', 'u.name as actor'], 'correction_page')->withQueryString(),
            'pendingReminderPolicies' => DB::table('leave_pending_reminder_policies')->orderByDesc('effective_from')
                ->paginate(10, ['*'], 'reminder_page')->withQueryString(),
            'pendingReminderEnabled' => (bool) config('leave_automation.pending_reminder_enabled'),
            'correctionToday' => now('Asia/Kuala_Lumpur')->toDateString(),
            'latestCorrectionEffective' => DB::table('leave_correction_policies')->max('effective_from'),
            'categories' => DB::table('employment_categories')->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'entitlementDrafts' => DB::table('leave_entitlement_rule_drafts')->join('employment_categories', 'employment_categories.id', '=', 'leave_entitlement_rule_drafts.category_id')->orderBy('band_description')->get(['leave_entitlement_rule_drafts.id', 'policy_version_id', 'category_id', 'band_description', 'annual_half_day_units', 'min_service_years', 'max_service_years', 'min_inclusive', 'max_inclusive', 'leave_entitlement_rule_drafts.cancelled_at', 'leave_entitlement_rule_drafts.cancelled_by', 'employment_categories.name as category_name']),
            'entitlementHistory' => DB::table('leave_entitlement_draft_history')->join('employment_categories', 'employment_categories.id', '=', 'leave_entitlement_draft_history.previous_category_id')->orderByDesc('leave_entitlement_draft_history.id')->get(['leave_entitlement_draft_history.id', 'entitlement_draft_id', 'previous_band_description', 'previous_annual_half_day_units', 'previous_service_band', 'leave_entitlement_draft_history.created_at', 'employment_categories.name as previous_category_name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedInput($request);
        DB::transaction(function () use ($request, $data): void {
            $weekdays = $data['working_weekdays'] ?? null;
            if ($weekdays !== null) {
                $weekdays = array_map('intval', $weekdays);
                sort($weekdays);
            }
            $id = DB::table('leave_policy_versions')->insertGetId([
                'label' => $data['label'], 'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null,
                'working_weekdays' => $weekdays === null ? null : json_encode($weekdays, JSON_THROW_ON_ERROR),
                'work_start' => $data['work_start'] ?? null, 'session_boundary' => $data['session_boundary'] ?? null, 'work_end' => $data['work_end'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->getKey(), 'action_code' => 'leave.policy.draft_created',
                'target_ref' => 'policy_version:'.$id, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['policy_version']],
            ]);
        });

        return to_route('leave.policy.drafts.index')->with('success', 'Draf dasar ditambah.');
    }

    public function update(Request $request, int $versionId): RedirectResponse
    {
        $data = $this->validatedInput($request);
        DB::transaction(function () use ($request, $versionId, $data): void {
            $version = DB::table('leave_policy_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($version === null, 404);
            if ($version->entitlement_confirmed_at !== null || $version->entitlement_confirmed_by !== null || $version->confirmed_at !== null || $version->confirmed_by !== null || $version->schedule_simulated_at !== null || $version->schedule_simulated_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null) {
                throw ValidationException::withMessages(['label' => 'Dasar yang disahkan tidak boleh diubah.']);
            }
            $previous = [
                'label' => $version->label, 'effective_from' => $version->effective_from, 'effective_to' => $version->effective_to,
                'working_weekdays' => $version->working_weekdays === null ? null : json_decode($version->working_weekdays, true, 512, JSON_THROW_ON_ERROR),
                'work_start' => $version->work_start, 'session_boundary' => $version->session_boundary, 'work_end' => $version->work_end,
            ];
            $weekdays = $data['working_weekdays'] ?? null;
            if ($weekdays !== null) {
                $weekdays = array_map('intval', $weekdays);
                sort($weekdays);
            }
            DB::table('leave_policy_history')->insert([
                'policy_version_id' => $versionId, 'previous_state' => json_encode($previous, JSON_THROW_ON_ERROR),
                'actor_id' => $request->user()->getKey(), 'created_at' => now(),
            ]);
            DB::table('leave_policy_versions')->where('id', $versionId)->update([
                'label' => $data['label'], 'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null,
                'working_weekdays' => $weekdays === null ? null : json_encode($weekdays, JSON_THROW_ON_ERROR),
                'work_start' => $data['work_start'] ?? null, 'session_boundary' => $data['session_boundary'] ?? null,
                'work_end' => $data['work_end'] ?? null, 'updated_at' => now(),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->getKey(), 'action_code' => 'leave.policy.draft_updated',
                'target_ref' => 'policy_version:'.$versionId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['policy_version']],
            ]);
        }, 3);

        return to_route('leave.policy.drafts.index')->with('success', 'Draf dasar dikemas kini.');
    }

    public function storeEntitlementDraft(Request $request, int $versionId): RedirectResponse
    {
        $data = $this->validatedEntitlement($request);
        try {
            DB::transaction(function () use ($request, $versionId, $data): void {
                $version = DB::table('leave_policy_versions')->where('id', $versionId)->lockForUpdate()->first();
                abort_if($version === null, 404);
                if ($version->entitlement_confirmed_at !== null || $version->entitlement_confirmed_by !== null || $version->confirmed_at !== null || $version->confirmed_by !== null || $version->schedule_simulated_at !== null || $version->schedule_simulated_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null) {
                    throw ValidationException::withMessages(['band_description' => 'Dasar yang disahkan tidak boleh diubah.']);
                }
                $category = DB::table('employment_categories')->where('id', $data['category_id'])->lockForUpdate()->first();
                if (! $category || ! $category->active) {
                    throw ValidationException::withMessages(['category_id' => 'Pilih kategori aktif.']);
                }
                $id = DB::table('leave_entitlement_rule_drafts')->insertGetId([
                    'policy_version_id' => $versionId, 'category_id' => $category->id, 'band_description' => $data['band_description'],
                    'annual_half_day_units' => $data['annual_half_day_units'], ...$this->bandFields($data), 'created_at' => now(), 'updated_at' => now(),
                ]);
                AuditEvent::query()->create([
                    'occurred_at' => now(), 'actor_id' => $request->user()->getKey(), 'action_code' => 'leave.entitlement.drafted',
                    'target_ref' => 'entitlement_draft:'.$id, 'outcome' => 'SUCCESS',
                    'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['entitlement_rule']],
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['band_description' => 'Label ini telah wujud bagi kategori dan versi tersebut.']);
        }

        return to_route('leave.policy.drafts.index')->with('success', 'Cadangan kelayakan ditambah ke draf.');
    }

    public function updateEntitlementDraft(Request $request, int $versionId, int $ruleId): RedirectResponse
    {
        $data = $this->validatedEntitlement($request);
        try {
            DB::transaction(function () use ($request, $versionId, $ruleId, $data): void {
                $version = DB::table('leave_policy_versions')->where('id', $versionId)->lockForUpdate()->first();
                abort_if($version === null, 404);
                if ($version->entitlement_confirmed_at !== null || $version->entitlement_confirmed_by !== null || $version->confirmed_at !== null || $version->confirmed_by !== null || $version->schedule_simulated_at !== null || $version->schedule_simulated_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null) {
                    throw ValidationException::withMessages(['band_description' => 'Dasar yang disahkan tidak boleh diubah.']);
                }
                $rule = DB::table('leave_entitlement_rule_drafts')->where('id', $ruleId)->where('policy_version_id', $versionId)->lockForUpdate()->first();
                abort_if($rule === null, 404);
                if ($rule->cancelled_at !== null || $rule->cancelled_by !== null) {
                    throw ValidationException::withMessages(['band_description' => 'Pulihkan cadangan sebelum menyunting.']);
                }
                $category = DB::table('employment_categories')->where('id', $data['category_id'])->lockForUpdate()->first();
                if (! $category || ! $category->active) {
                    throw ValidationException::withMessages(['category_id' => 'Pilih kategori aktif.']);
                }
                DB::table('leave_entitlement_draft_history')->insert([
                    'entitlement_draft_id' => $ruleId, 'previous_category_id' => $rule->category_id,
                    'previous_band_description' => $rule->band_description, 'previous_annual_half_day_units' => $rule->annual_half_day_units,
                    'previous_service_band' => json_encode($this->bandFields((array) $rule), JSON_THROW_ON_ERROR),
                    'actor_id' => $request->user()->getKey(), 'created_at' => now(),
                ]);
                DB::table('leave_entitlement_rule_drafts')->where('id', $ruleId)->update([
                    'category_id' => $category->id, 'band_description' => $data['band_description'],
                    'annual_half_day_units' => $data['annual_half_day_units'], ...$this->bandFields($data), 'updated_at' => now(),
                ]);
                AuditEvent::query()->create([
                    'occurred_at' => now(), 'actor_id' => $request->user()->getKey(), 'action_code' => 'leave.entitlement.draft_updated',
                    'target_ref' => 'entitlement_draft:'.$ruleId, 'outcome' => 'SUCCESS',
                    'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['entitlement_rule']],
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['band_description' => 'Label ini telah wujud bagi kategori dan versi tersebut.']);
        }

        return to_route('leave.policy.drafts.index')->with('success', 'Cadangan kelayakan dikemas kini.');
    }

    public function setEntitlementCancellation(Request $request, int $versionId, int $ruleId): RedirectResponse
    {
        $data = $request->validate(['cancelled' => ['required', 'boolean']]);
        $cancelled = (bool) $data['cancelled'];
        DB::transaction(function () use ($request, $versionId, $ruleId, $cancelled): void {
            $version = DB::table('leave_policy_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($version === null, 404);
            if ($version->entitlement_confirmed_at !== null || $version->entitlement_confirmed_by !== null || $version->confirmed_at !== null || $version->confirmed_by !== null || $version->schedule_simulated_at !== null || $version->schedule_simulated_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null) {
                throw ValidationException::withMessages(['cancelled' => 'Dasar yang disahkan tidak boleh diubah.']);
            }
            $rule = DB::table('leave_entitlement_rule_drafts')->where('id', $ruleId)->where('policy_version_id', $versionId)->lockForUpdate()->first();
            abort_if($rule === null, 404);
            $isCancelled = $rule->cancelled_at !== null || $rule->cancelled_by !== null;
            if ($isCancelled === $cancelled) {
                throw ValidationException::withMessages(['cancelled' => 'Status cadangan ini telah berubah.']);
            }
            DB::table('leave_entitlement_rule_drafts')->where('id', $ruleId)->update([
                'cancelled_at' => $cancelled ? now() : null, 'cancelled_by' => $cancelled ? $request->user()->getKey() : null,
                'updated_at' => now(),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->getKey(),
                'action_code' => $cancelled ? 'leave.entitlement.draft_cancelled' : 'leave.entitlement.draft_restored',
                'target_ref' => 'entitlement_draft:'.$ruleId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['entitlement_rule']],
            ]);
        }, 3);

        return to_route('leave.policy.drafts.index')->with('success', 'Status cadangan dikemas kini.');
    }

    public function setVersionCancellation(Request $request, int $versionId): RedirectResponse
    {
        $data = $request->validate(['cancelled' => ['required', 'boolean']]);
        $cancelled = (bool) $data['cancelled'];
        DB::transaction(function () use ($request, $versionId, $cancelled): void {
            $version = DB::table('leave_policy_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($version === null, 404);
            if ($version->entitlement_confirmed_at !== null || $version->entitlement_confirmed_by !== null || $version->confirmed_at !== null || $version->confirmed_by !== null || $version->schedule_simulated_at !== null || $version->schedule_simulated_by !== null) {
                throw ValidationException::withMessages(['cancelled' => 'Versi yang disahkan tidak boleh diubah.']);
            }
            $isCancelled = $version->cancelled_at !== null || $version->cancelled_by !== null;
            if ($isCancelled === $cancelled) {
                throw ValidationException::withMessages(['cancelled' => 'Status versi ini telah berubah.']);
            }
            DB::table('leave_policy_versions')->where('id', $versionId)->update([
                'cancelled_at' => $cancelled ? now() : null, 'cancelled_by' => $cancelled ? $request->user()->getKey() : null,
                'updated_at' => now(),
            ]);
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->getKey(),
                'action_code' => $cancelled ? 'leave.policy.version_cancelled' : 'leave.policy.version_restored',
                'target_ref' => 'policy_version:'.$versionId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['policy_version']],
            ]);
        }, 3);

        return to_route('leave.policy.drafts.index')->with('success', 'Status draf dikemas kini.');
    }

    public function confirmEntitlementRules(Request $request, int $versionId): RedirectResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:120'], 'acknowledged' => ['accepted']]);
        try {
            DB::transaction(function () use ($request, $versionId, $data): void {
                abort_unless($request->user()->can('leave.entitlement.confirm'), 403);
                abort_if(DB::table('leave_working_schedule_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
                $version = DB::table('leave_policy_versions')->where('id', $versionId)->lockForUpdate()->first();
                abort_if($version === null, 404);
                if ($version->entitlement_confirmed_at !== null || $version->entitlement_confirmed_by !== null
                    || $version->cancelled_at !== null || $version->cancelled_by !== null
                    || $version->effective_to === null || trim($data['reference']) === '') {
                    throw new DomainException('Versi aktif belum disahkan dengan tarikh tamat dan rujukan diperlukan.');
                }
                $overlap = DB::table('leave_policy_versions')->where('id', '!=', $versionId)
                    ->where(fn ($q) => $q->whereNotNull('entitlement_confirmed_at')->orWhereNotNull('entitlement_confirmed_by'))
                    ->where('effective_from', '<=', $version->effective_to)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $version->effective_from))->exists();
                if ($overlap) {
                    throw new DomainException('Tempoh bertindih dengan versi kadar kelayakan yang telah disahkan.');
                }
                $rules = DB::table('leave_entitlement_rule_drafts')->where('policy_version_id', $versionId)
                    ->whereNull('cancelled_at')->whereNull('cancelled_by')->orderBy('id')->lockForUpdate()->get();
                if ($rules->isEmpty()) {
                    throw new DomainException('Sekurang-kurangnya satu band berstruktur diperlukan.');
                }
                foreach ($rules->groupBy('category_id') as $categoryId => $group) {
                    $category = DB::table('employment_categories')->where('id', $categoryId)->lockForUpdate()->first();
                    if ($category === null || ! $category->active) {
                        throw new DomainException('Kategori dalam band mestilah aktif.');
                    }
                    $seen = [];
                    foreach ($group as $rule) {
                        EntitlementServiceBand::assertValid($rule);
                        foreach ($seen as $other) {
                            if (EntitlementServiceBand::overlaps($rule, $other)) {
                                throw new DomainException('Band bertindih bagi kategori '.$category->name.'.');
                            }
                        }
                        $seen[] = $rule;
                    }
                }
                DB::table('leave_policy_versions')->where('id', $versionId)->update([
                    'entitlement_confirmed_at' => now(), 'entitlement_confirmed_by' => $request->user()->id,
                    'entitlement_confirmation_reference' => trim($data['reference']), 'updated_at' => now(),
                ]);
                AuditEvent::query()->create([
                    'occurred_at' => now(), 'actor_id' => $request->user()->id, 'action_code' => 'leave.entitlement.rules_confirmed',
                    'target_ref' => 'policy_version:'.$versionId, 'outcome' => 'SUCCESS',
                    'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['entitlement_rules']],
                ]);
            }, 3);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['reference' => $e->getMessage()]);
        }

        return to_route('leave.policy.drafts.index')->with('success', 'Band kadar kelayakan disahkan untuk pembangunan.');
    }

    private function bandFields(array $data): array
    {
        return [
            'min_service_years' => $data['min_service_years'] ?? null,
            'max_service_years' => $data['max_service_years'] ?? null,
            'min_inclusive' => $data['min_inclusive'] ?? null,
            'max_inclusive' => $data['max_inclusive'] ?? null,
        ];
    }

    public function confirmScheduleSimulation(Request $request, int $versionId, ConfirmedVersionLookup $lookup): RedirectResponse
    {
        $request->validate(['acknowledge_schedule' => ['accepted']]);
        abort_unless(Schema::hasTable('leave_calendar_usage_snapshots'), 503);
        DB::transaction(function () use ($request, $versionId, $lookup): void {
            abort_if(DB::table('leave_working_schedule_guard')->where('id', 1)->lockForUpdate()->first() === null, 503);
            $version = DB::table('leave_policy_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_if($version === null, 404);
            if ($version->confirmed_at !== null || $version->confirmed_by !== null || $version->schedule_simulated_at !== null || $version->schedule_simulated_by !== null || $version->cancelled_at !== null || $version->cancelled_by !== null || $version->effective_to === null || $version->effective_to < $version->effective_from) {
                throw ValidationException::withMessages(['acknowledge_schedule' => 'Pilih draf aktif dengan tempoh mula dan tamat yang sah.']);
            }
            if (DB::table('leave_calendar_usage_snapshots')->whereBetween('leave_date', [$version->effective_from, $version->effective_to])->exists()) {
                throw ValidationException::withMessages(['acknowledge_schedule' => 'Simulasi ditangguhkan kerana tarikh versi ini mempunyai snapshot permohonan.']);
            }
            $others = DB::table('leave_policy_versions')->where('id', '!=', $versionId)->where('effective_from', '<=', $version->effective_to)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $version->effective_from))->get();
            foreach ($others as $other) {
                if (($other->schedule_simulated_at === null) !== ($other->schedule_simulated_by === null)
                    || ($other->confirmed_at === null) !== ($other->confirmed_by === null)
                    || ($other->cancelled_at === null) !== ($other->cancelled_by === null)
                    || $other->schedule_simulated_at !== null || $other->confirmed_at !== null) {
                    throw ValidationException::withMessages(['acknowledge_schedule' => 'Tempoh bertindih dengan jadual simulasi atau versi tidak konsisten.']);
                }
            }
            DB::table('leave_policy_versions')->where('id', $versionId)->update([
                'schedule_simulated_by' => $request->user()->getKey(), 'schedule_simulated_at' => now(), 'updated_at' => now(),
            ]);
            try {
                $lookup->workingScheduleFor($version->effective_from);
            } catch (\RuntimeException) {
                throw ValidationException::withMessages(['acknowledge_schedule' => 'Hari bekerja dan masa sesi mesti lengkap dan sah.']);
            }
            AuditEvent::query()->create([
                'occurred_at' => now(), 'actor_id' => $request->user()->getKey(), 'action_code' => 'leave.policy.schedule_simulated',
                'target_ref' => 'policy_version:'.$versionId, 'outcome' => 'SUCCESS',
                'metadata' => ['source' => 'policy_draft_ui', 'changed_fields' => ['working_schedule']],
            ]);
        }, 3);

        return to_route('leave.policy.drafts.index')->with('success', 'Jadual sintetik disahkan untuk simulasi tempatan sahaja.');
    }

    /** @return array<string, mixed> */
    private function validatedEntitlement(Request $request): array
    {
        $request->merge(['band_description' => is_string($request->input('band_description')) ? trim($request->input('band_description')) : $request->input('band_description')]);
        $data = $request->validate([
            'category_id' => ['required', 'integer'],
            'band_description' => ['required', 'string', 'max:255'],
            'annual_half_day_units' => ['present', 'nullable', 'integer', 'min:0', 'max:100000'],
            'min_service_years' => ['nullable', 'integer', 'min:0', 'max:100'],
            'max_service_years' => ['nullable', 'integer', 'min:0', 'max:100'],
            'min_inclusive' => ['nullable', 'boolean'],
            'max_inclusive' => ['nullable', 'boolean'],
        ]);

        if (isset($data['min_service_years']) || isset($data['max_service_years'])) {
            try {
                EntitlementServiceBand::assertValid((object) [...$this->bandFields($data), 'annual_half_day_units' => $data['annual_half_day_units']]);
            } catch (DomainException $e) {
                throw ValidationException::withMessages(['min_service_years' => $e->getMessage()]);
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function validatedInput(Request $request): array
    {
        $request->merge(['label' => is_string($request->input('label')) ? trim($request->input('label')) : $request->input('label')]);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:255'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'working_weekdays' => ['present', 'nullable', 'array', 'min:1', 'max:7'],
            'working_weekdays.*' => ['integer', 'distinct', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'work_start' => ['nullable', 'date_format:H:i'],
            'session_boundary' => ['nullable', 'date_format:H:i'],
            'work_end' => ['nullable', 'date_format:H:i'],
        ]);
        foreach ([['work_start', 'session_boundary'], ['session_boundary', 'work_end'], ['work_start', 'work_end']] as [$first, $last]) {
            if (isset($data[$first], $data[$last]) && $data[$first] >= $data[$last]) {
                throw ValidationException::withMessages([$last => 'Masa mesti mengikut urutan yang sah.']);
            }
        }

        return $data;
    }
}
