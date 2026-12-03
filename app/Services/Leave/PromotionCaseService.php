<?php

namespace App\Services\Leave;

use App\Models\AuditEvent;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class PromotionCaseService
{
    public const PERMISSIONS = [
        'record' => 'leave.adjustment.prepare',
        'validate' => 'leave.entitlement.confirm',
        'calculate' => 'leave.entitlement.confirm',
        'cap' => 'leave.entitlement.confirm',
        'prepare' => 'leave.adjustment.prepare',
        'approve' => 'leave.adjustment.decide',
        'reject' => 'leave.adjustment.decide',
    ];

    public function __construct(
        private readonly PromotionEntitlementAdjustmentService $promotion,
        private readonly TabungCapacity $capacity,
        private readonly LeaveAdjustmentService $adjustments,
        private readonly LedgerPostedTotals $totals,
    ) {}

    public static function canView(?User $actor): bool
    {
        return $actor !== null && $actor->can('leave.entitlement.view') && ($actor->can('leave.adjustment.prepare')
            || $actor->can('leave.entitlement.confirm') || $actor->can('leave.adjustment.decide'));
    }

    public function record(int $actorId, int $employeeId, string $date): int
    {
        return DB::transaction(function () use ($actorId, $employeeId, $date): int {
            $this->authorize($actorId, 'record');
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            $this->assertTarget($actorId, $employee);
            if (substr($date, 0, 4) !== now('Asia/Kuala_Lumpur')->format('Y')
                || $date < $employee->service_start || ($employee->service_end !== null && $date > $employee->service_end)) {
                throw new DomainException('Pilih tarikh dalam tahun semasa dan dalam tempoh perkhidmatan.');
            }
            $existing = DB::table('leave_promotion_cases')->where('employee_id', $employeeId)->where('effective_on', $date)->first();
            if ($existing !== null) {
                return (int) $existing->id;
            }
            $id = DB::table('leave_promotion_cases')->insertGetId([
                'employee_id' => $employeeId, 'effective_on' => $date, 'created_by' => $actorId, 'created_at' => now(),
            ]);
            $this->audit($actorId, $id, 'recorded', ['changed_fields' => ['effective_on']]);

            return $id;
        }, 3);
    }

    public function advance(int $actorId, int $id, string $step, array $data): void
    {
        $candidate = DB::table('leave_promotion_cases')->where('id', $id)->first();
        abort_if($candidate === null, 404);

        DB::transaction(function () use ($actorId, $id, $step, $data, $candidate): void {
            $this->authorize($actorId, $step);
            $employee = DB::table('employees')->where('id', $candidate->employee_id)->lockForUpdate()->first();
            $this->assertTarget($actorId, $employee);
            $case = DB::table('leave_promotion_cases')->where('id', $id)->lockForUpdate()->first();
            $adjustment = $this->adjustment($case, true);
            if (in_array($step, ['approve', 'reject'], true) && $adjustment?->decision_key === ($data['key'] ?? null)
                && $adjustment?->decision_key !== null) {
                $this->decide($actorId, $case, $step, $data);

                return;
            }
            $reasons = $this->availability($case, $employee, $actorId, $adjustment);
            if ($reasons[$step] !== null) {
                throw new DomainException($reasons[$step]);
            }

            if ($step === 'approve') {
                $this->assertCap($case, $this->freshAssessment($case, $employee));
            }

            match ($step) {
                'validate' => $this->validateEmployment($actorId, $case, $employee, $data['reference']),
                'calculate' => $this->calculate($actorId, $case, $employee),
                'cap' => $this->confirmCap($actorId, $case, $employee, $data['reference'] ?? null),
                'prepare' => $this->prepare($actorId, $case, $employee),
                'approve', 'reject' => $this->decide($actorId, $case, $step, $data),
            };
        }, 3);
    }

    public function employment(object $employee, string $date): ?array
    {
        return $this->promotion->employment($employee, $date);
    }

    public function hasExistingCap(object $case, object $employee): bool
    {
        try {
            return $this->assess($case, $employee)['cap_confirmation_id'] !== null;
        } catch (DomainException) {
            return false;
        }
    }

    public function adjustment(object $case, bool $lock = false): ?object
    {
        if ($case->adjustment_id === null) {
            return null;
        }
        $query = DB::table('leave_balance_adjustments')->where('id', $case->adjustment_id);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function balances(object $case): ?array
    {
        if ($case->calculated_at === null) {
            return null;
        }
        $annualId = DB::table('leave_annual_accounts')->where('employee_id', $case->employee_id)
            ->where('leave_year', substr($case->effective_on, 0, 4))->value('id');
        $tabungId = DB::table('leave_tabung_accounts')->where('employee_id', $case->employee_id)->value('id');

        return $annualId === null || $tabungId === null ? null : $this->balanceSnapshot((int) $annualId, (int) $tabungId);
    }

    private function balanceSnapshot(int $annualId, int $tabungId): array
    {
        return DB::transaction(fn (): array => $this->totals->forAccounts($annualId, $tabungId)
            + ['pending_units' => $this->totals->pendingAnnualUnits($annualId)]);
    }

    public function availability(object $case, object $employee, int $actorId, ?object $adjustment): array
    {
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $own = (int) $employee->user_id === $actorId ? 'Tindakan pada akaun sendiri tidak dibenarkan.' : null;
        $expired = substr($today, 0, 4) !== substr($case->effective_on, 0, 4)
            ? 'Kes ini di luar tahun semasa dan perlu semakan HR.' : null;
        $validation = $case->validated_at === null ? 'Sahkan rekod pekerjaan dan rujukan HR dahulu.' : null;
        $calculation = $case->calculated_at === null ? 'Jalankan pengiraan impak dahulu.' : null;
        $cap = $case->cap_confirmation_id === null ? 'Sahkan had penuh Tabung dahulu.' : null;
        $due = $case->effective_on > $today ? 'Tunggu sehingga tarikh kuat kuasa.' : null;
        $decision = $adjustment === null ? 'Tunggu Eksekutif HR menyediakan top-up.'
            : ($adjustment->status !== 'PENDING' ? 'Keputusan telah direkodkan.'
                : ((int) $adjustment->prepared_by === $actorId ? 'Top-up mesti diputuskan oleh Pengurus HR yang bebas.' : null));
        $assessment = null;
        $issue = null;
        if ($own === null && $expired === null && $due === null && $validation === null && $adjustment?->status !== 'APPROVED'
            && $adjustment?->status !== 'REJECTED') {
            try {
                $assessment = $this->assess($case, $employee);
            } catch (DomainException $exception) {
                $issue = $exception->getMessage();
            }
        }
        $stale = $assessment !== null && $calculation === null
            && $this->figures($assessment) != json_decode($case->calculation, true, flags: JSON_THROW_ON_ERROR)
            ? 'Kadar atau jumlah telah berubah. Kira semula impak sebelum meneruskan.' : null;
        $capConflict = ($assessment['cap_conflict'] ?? false) ? 'Rekod had sedia ada tidak sepadan. Semakan HR diperlukan.' : null;

        if ($assessment !== null && $assessment['cap_confirmation_id'] === null && $capConflict === null
            && DB::table('leave_tabung_cap_confirmations')->where('annual_account_id', $assessment['annual_account_id'])
                ->where('effective_from', '>', $case->effective_on)->exists()) {
            $capConflict = 'Had pada tarikh yang lebih lewat telah direkodkan. Semakan HR diperlukan.';
        }

        $balanceChanged = null;
        if ($adjustment?->status === 'PENDING' && $decision === null && $issue === null) {
            $snapshot = $this->balanceSnapshot((int) $adjustment->annual_account_id, (int) $adjustment->tabung_account_id);
            if ($snapshot['annual_half_day_units'] !== (int) $adjustment->prepared_balance
                || $snapshot['pending_units'] !== (int) $adjustment->prepared_pending) {
                $balanceChanged = 'Baki atau tempahan berubah selepas penyediaan. Tolak top-up untuk semakan HR.';
            }
        }

        return [
            'validate' => $own ?? $expired ?? ($validation === null ? 'Rekod pekerjaan telah disemak.'
                : ($this->employment($employee, $case->effective_on) === null ? 'Tiada rekod pertukaran kategori yang sepadan dengan tarikh ini.' : null)),
            'calculate' => $own ?? $expired ?? $validation ?? $due ?? $issue
                ?? ($adjustment !== null ? 'Top-up telah direkodkan.'
                    : ($calculation === null && $stale === null ? 'Impak telah dikira.' : null)),
            'cap' => $own ?? $expired ?? $validation ?? $due ?? $calculation ?? $issue ?? $stale ?? $capConflict
                ?? ($cap === null ? 'Had penuh Tabung telah disahkan.' : null),
            'prepare' => $own ?? $expired ?? $validation ?? $due ?? $calculation ?? $cap ?? $issue ?? $stale ?? $capConflict
                ?? ($adjustment !== null ? 'Rekod top-up sudah wujud.' : null),
            'approve' => $own ?? $decision ?? $expired ?? $due ?? $issue ?? $stale ?? $capConflict ?? $balanceChanged,
            'reject' => $own ?? $decision,
        ];
    }

    private function validateEmployment(int $actor, object $case, object $employee, string $reference): void
    {
        $employment = $this->promotion->employment($employee, $case->effective_on, true);
        if ($employment === null) {
            throw new DomainException('Tiada rekod pekerjaan yang sepadan.');
        }
        $this->update($case, [
            'assignment_id' => $employment['assignment_id'], 'validated_by' => $actor, 'validated_at' => now(),
            'evidence_reference' => $reference, 'employment' => json_encode($employment, JSON_THROW_ON_ERROR),
        ]);
        $this->audit($actor, $case->id, 'employment_validated', [
            'changed_fields' => ['assignment_id', 'effective_on', 'evidence_reference'],
            'correlation_id' => 'employee_assignment:'.$employment['assignment_id'],
        ]);
    }

    private function calculate(int $actor, object $case, object $employee): void
    {
        $details = $this->assess($case, $employee, true);
        $figures = $this->figures($details);
        $this->update($case, [
            'calculation' => json_encode($figures, JSON_THROW_ON_ERROR), 'calculated_at' => now(),
        ]);
        $this->audit($actor, $case->id, 'impact_calculated', ['changed_fields' => array_keys($figures)]);
    }

    private function confirmCap(int $actor, object $case, object $employee, ?string $reference): void
    {
        $details = $this->freshAssessment($case, $employee);
        $capId = $details['cap_confirmation_id'];
        if ($capId === null) {
            if ($reference === null) {
                throw new DomainException('Nyatakan catatan pengesahan had.');
            }
            $key = 'promotion-case:'.$case->id.':cap';
            $this->capacity->confirmRate($actor, $details['annual_account_id'], $case->effective_on, $details['new_rate_units'],
                $reference, $key, (int) $case->id);
            $capId = DB::table('leave_tabung_cap_confirmations')->where('operation_key', $key)->value('id');
        }
        $this->update($case, ['cap_confirmation_id' => $capId]);
        $this->audit($actor, $case->id, 'cap_linked', ['correlation_id' => 'tabung_cap:'.$capId]);
    }

    private function prepare(int $actor, object $case, object $employee): void
    {
        $details = $this->freshAssessment($case, $employee);
        $this->assertCap($case, $details);
        // Previously prepared promotion adjustments retain their original evidence and participants.
        $id = $details['existing_adjustment_id'] ?? $this->promotion->prepare(
            $actor, (int) $case->employee_id, $case->evidence_reference
        )['adjustment_id'];
        $this->update($case, ['adjustment_id' => $id]);
        $this->audit($actor, $case->id, 'adjustment_linked', ['correlation_id' => 'leave_adjustment:'.$id]);
    }

    private function decide(int $actor, object $case, string $step, array $data): void
    {
        $this->adjustments->decide($actor, (int) $case->adjustment_id, [
            'decision' => $step === 'approve' ? 'APPROVED' : 'REJECTED',
            'reason' => $data['reason'], 'key' => $data['key'],
        ], promotionCaseId: (int) $case->id);
    }

    private function assess(object $case, object $employee, bool $lock = false): array
    {
        $employment = $this->promotion->employment($employee, $case->effective_on, $lock);
        if ($employment === null || $employment['assignment_id'] !== (int) $case->assignment_id) {
            throw new DomainException('Rekod pekerjaan berubah sejak semakan. Semakan HR diperlukan.');
        }
        $details = $this->promotion->assess($employee, $lock);
        if ($details['effective_on'] !== $case->effective_on) {
            throw new DomainException('Tarikh pengiraan tidak sepadan dengan rekod kes.');
        }

        return $details;
    }

    private function freshAssessment(object $case, object $employee): array
    {
        $details = $this->assess($case, $employee, true);
        if ($this->figures($details) != json_decode($case->calculation, true, flags: JSON_THROW_ON_ERROR)) {
            throw new DomainException('Kadar atau jumlah telah berubah. Kira semula impak sebelum meneruskan.');
        }

        return $details;
    }

    private function assertCap(object $case, array $details): void
    {
        if ($details['cap_confirmation_id'] !== (int) $case->cap_confirmation_id) {
            throw new DomainException('Pengesahan had Tabung tidak lagi sepadan dengan kes ini.');
        }
    }

    private function figures(array $details): array
    {
        return array_intersect_key($details, array_flip(['year', 'old_rate_units', 'new_rate_units', 'prorated_units', 'adjustment_units']));
    }

    private function authorize(int $actorId, string $step): void
    {
        $actor = User::query()->whereKey($actorId)->lockForUpdate()->first();
        abort_unless(app()->environment(['local', 'testing']) && $actor !== null && $actor->status === 'ACTIVE'
            && $actor->username !== null && self::canView($actor) && $actor->can(self::PERMISSIONS[$step]), 403);
    }

    private function assertTarget(int $actorId, ?object $employee): void
    {
        if ($employee === null || (int) $employee->user_id === $actorId) {
            throw new DomainException('Pilih rekod pekerja lain yang sah.');
        }
    }

    private function update(object $case, array $values): void
    {
        DB::table('leave_promotion_cases')->where('id', $case->id)->update($values);
    }

    private function audit(int $actor, int $id, string $action, array $metadata): void
    {
        AuditEvent::query()->create([
            'occurred_at' => now(), 'actor_id' => $actor, 'action_code' => 'hr.leave.promotion_case.'.$action,
            'target_ref' => 'leave_promotion_case:'.$id, 'outcome' => 'SUCCESS', 'metadata' => ['source' => 'promotion_case'] + $metadata,
        ]);
    }
}
