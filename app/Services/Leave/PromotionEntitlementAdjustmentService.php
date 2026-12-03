<?php

namespace App\Services\Leave;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** CT-DEC-033: current-year calendar-day prorata for one confirmed promotion. */
class PromotionEntitlementAdjustmentService
{
    public function __construct(
        private readonly AnnualEntitlementRateResolver $rates,
        private readonly PromotionProrataCalculator $calculator,
        private readonly TabungCapacity $capacity,
        private readonly LeaveAdjustmentService $adjustments,
        private readonly LedgerPostedTotals $totals,
    ) {}

    public function preview(int $actorId, int $employeeId): array
    {
        try {
            $details = $this->inspect($employeeId);
            $status = $details['adjustment_status'];
            $details['is_own_account'] = $details['user_id'] === $actorId;
            unset($details['user_id']);
            $reason = match ($status) {
                'PENDING' => 'Pelarasan promosi sedang menunggu pengesahan HR bebas.',
                'APPROVED' => 'Pelarasan promosi telah diluluskan dan dimasukkan dalam jumlah kelayakan.',
                'REJECTED' => 'Pelarasan promosi terdahulu ditolak; semakan HR diperlukan sebelum tindakan lanjut.',
                default => null,
            };

            return $details + ['available' => $status === null && ! $details['is_own_account'],
                'reason' => $details['is_own_account'] ? 'Pelarasan akaun sendiri tidak dibenarkan.' : $reason];
        } catch (DomainException $exception) {
            return ['available' => false, 'reason' => $exception->getMessage(), 'year' => (int) now('Asia/Kuala_Lumpur')->format('Y'),
                'effective_on' => null, 'old_rate_units' => null, 'new_rate_units' => null, 'prorated_units' => null,
                'adjustment_units' => null, 'adjustment_status' => null, 'existing_adjustment_id' => null, 'summary' => null];
        }
    }

    /** Calculation for the pilot before the new Tabung rate is confirmed. */
    public function assess(object $employee, bool $lock = false): array
    {
        return $this->inspectLocked($employee, $lock, requireCap: false);
    }

    public function employment(object $employee, string $date, bool $lock = false): ?array
    {
        $query = DB::table('employee_assignments as a')
            ->join('employment_categories as category', 'category.id', '=', 'a.category_id')
            ->where('a.employee_id', $employee->id)->where('a.effective_from', '<=', $date)
            ->orderByDesc('a.effective_from')->limit(2);
        if ($lock) {
            $query->lockForUpdate();
        }
        $assignments = $query->get([
            'a.id', 'a.category_id', 'a.effective_from', 'a.effective_to', 'category.name',
        ]);
        $new = $assignments[0] ?? null;
        $old = $assignments[1] ?? null;
        if ($new === null || $old === null || $new->effective_from !== $date
            || $old->effective_to !== date('Y-m-d', strtotime($date.' -1 day'))
            || $new->category_id === $old->category_id) {
            return null;
        }

        $record = DB::table('employee_promotion_cases')->where('assignment_id', $new->id)
            ->where('old_assignment_id', $old->id)->whereNotNull('confirmed_at')->first(['old_position', 'new_position']);

        return [
            'assignment_id' => (int) $new->id,
            'old_position' => $record?->old_position ?? $this->positionAt((int) $employee->user_id, $old->effective_to),
            'new_position' => $record?->new_position ?? $this->positionAt((int) $employee->user_id, $date),
            'old_category' => $old->name,
            'new_category' => $new->name,
            'effective_on' => $new->effective_from,
        ];
    }

    /** The self profile caller must supply the employee linked to the signed-in account. */
    public function ownPostedSummary(int $employeeId): ?array
    {
        try {
            $details = $this->inspect($employeeId);

            return $details['adjustment_status'] === 'APPROVED' ? $details['summary'] : null;
        } catch (DomainException) {
            return null;
        }
    }

    /** Recalculate under employee/account locks, confirm the effective cap and prepare one independent AL adjustment. */
    public function prepare(int $actorId, int $employeeId, string $evidenceReference): array
    {
        $this->assertLocal();
        $evidenceReference = trim($evidenceReference);
        if ($evidenceReference === '' || strlen($evidenceReference) > 120) {
            throw new DomainException('Rujukan pengesahan kenaikan pangkat HR diperlukan.');
        }

        return DB::transaction(function () use ($actorId, $employeeId, $evidenceReference): array {
            $user = User::query()->whereKey($actorId)->lockForUpdate()->first();
            if ($user === null || $user->status !== 'ACTIVE' || $user->username === null
            || ! $user->can('leave.adjustment.prepare')) {
                throw new DomainException('Kebenaran penyediaan pelarasan diperlukan.');
            }
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            if ($employee === null || (int) $employee->user_id === $actorId) {
                throw new DomainException('Pelarasan akaun sendiri tidak dibenarkan.');
            }
            $details = $this->inspectLocked($employee);
            unset($details['user_id']);
            if ($details['existing_adjustment_id'] !== null) {
                $existing = DB::table('leave_balance_adjustments')->where('id', $details['existing_adjustment_id'])->first();
                if ($existing === null || $existing->evidence_reference !== $evidenceReference || $existing->status === 'REJECTED') {
                    throw new DomainException('Rekod pelarasan promosi sedia ada memerlukan semakan HR.');
                }

                return ['adjustment_id' => (int) $existing->id] + $details;
            }

            $reason = sprintf(
                'CT-DEC-033 promosi %s; kadar asal %s unit separuh hari, kadar baharu %s; prorata tahun %s = %s; pelarasan AL positif %s unit. Rujukan: %s',
                $details['effective_on'], $details['old_rate_units'], $details['new_rate_units'], $details['year'],
                $details['prorated_units'], $details['adjustment_units'], $evidenceReference,
            );
            $key = self::adjustmentKey($employeeId, $details['year'], $details['effective_on']);
            $adjustmentId = $this->adjustments->prepare($actorId, [
                'employee' => $employeeId, 'leave_year' => $details['year'], 'bucket' => 'AL', 'units' => $details['adjustment_units'],
                'reason' => $reason, 'evidence_reference' => $evidenceReference, 'key' => $key,
            ]);

            return ['adjustment_id' => $adjustmentId] + $details;
        }, 3);
    }

    private function inspect(int $employeeId): array
    {
        $employee = DB::table('employees')->where('id', $employeeId)->first();
        if ($employee === null) {
            throw new DomainException('Rekod pekerja tidak ditemui.');
        }

        return $this->inspectLocked($employee, false, true);
    }

    private function inspectLocked(object $employee, bool $lock = true, bool $withSummary = false, bool $requireCap = true): array
    {
        $this->assertLocal();
        $today = now('Asia/Kuala_Lumpur')->toDateString();
        $year = (int) substr($today, 0, 4);
        $yearStart = sprintf('%04d-01-01', $year);
        $yearEnd = sprintf('%04d-12-31', $year);
        if ($employee->service_start > $yearStart || ($employee->service_end !== null && $employee->service_end < $yearEnd)) {
            throw new DomainException('Promosi prorata ini memerlukan perkhidmatan sepanjang tahun dan rekod pekerja yang masih aktif.');
        }

        $assignmentQuery = DB::table('employee_assignments as assignment')
            ->join('employment_categories as category', 'category.id', '=', 'assignment.category_id')
            ->where('assignment.employee_id', $employee->id)->where('assignment.effective_from', '<=', $yearEnd)
            ->where(fn ($query) => $query->whereNull('assignment.effective_to')->orWhere('assignment.effective_to', '>=', $yearStart))
            ->orderBy('assignment.effective_from');
        if ($lock) {
            $assignmentQuery->lockForUpdate();
        }
        $assignments = $assignmentQuery->get(['assignment.effective_from', 'assignment.effective_to', 'category.code as category_code', 'category.name as category_name']);
        if ($assignments->count() !== 2 || $assignments[0]->effective_from > $yearStart
            || $assignments[0]->effective_to !== date('Y-m-d', strtotime($assignments[1]->effective_from.' -1 day'))
            || $assignments[1]->effective_from <= $yearStart || $assignments[1]->effective_from > $today
            || $assignments[1]->effective_to !== null || $assignments[0]->category_code === $assignments[1]->category_code) {
            throw new DomainException('Diperlukan satu pertukaran kategori promosi yang berkuat kuasa dalam tahun semasa; sejarah kompleks perlu semakan HR.');
        }
        $promotionDate = $assignments[1]->effective_from;
        $old = $this->rates->resolve($employee->service_start, $employee->confirmation_date, $employee->service_end,
            $assignments[0]->category_code, $yearStart);
        $new = $this->rates->resolve($employee->service_start, $employee->confirmation_date, $employee->service_end,
            $assignments[1]->category_code, $promotionDate);
        if ($old['status'] !== 'SUGGESTED' || $new['status'] !== 'SUGGESTED'
            || $old['annual_half_day_units'] === null || $new['annual_half_day_units'] === null) {
            throw new DomainException('Kadar lama dan baharu mesti masing-masing sepadan dengan satu peraturan kelayakan yang disahkan.');
        }
        $annualQuery = DB::table('leave_annual_accounts')->where('employee_id', $employee->id)->where('leave_year', $year);
        $tabungQuery = DB::table('leave_tabung_accounts')->where('employee_id', $employee->id);
        if ($lock) {
            $annualQuery->lockForUpdate();
            $tabungQuery->lockForUpdate();
        }
        $annual = $annualQuery->first();
        $tabung = $tabungQuery->first();
        $confirmationQuery = $annual === null ? null : DB::table('leave_annual_entitlement_confirmations')->where('annual_account_id', $annual->id);
        if ($lock) {
            $confirmationQuery?->lockForUpdate();
        }
        $confirmation = $confirmationQuery?->first();
        if ($annual === null || $tabung === null || $confirmation === null
            || (int) $confirmation->confirmed_half_day_units !== (int) $old['annual_half_day_units']
            || ! DB::table('leave_ledger_entries')->where('annual_account_id', $annual->id)->where('kind', 'annual_entitlement_credit')
                ->where('signed_half_day_units', $confirmation->confirmed_half_day_units)->exists()
            || DB::table('leave_annual_year_closes')->where('annual_account_id', $annual->id)->exists()) {
            throw new DomainException('Kelayakan asal mesti sama dengan kadar tahun penuh yang telah disahkan dan dikreditkan; akaun mesti terbuka.');
        }
        if ($this->capacity->confirmedCapAt((int) $employee->id, $year, $yearStart) !== (int) $old['annual_half_day_units']) {
            throw new DomainException('Had Tabung asal pada 1 Januari mesti disahkan sepadan dengan kadar jawatan asal.');
        }
        $promotionCap = DB::table('leave_tabung_cap_confirmations as rate')
            ->join('leave_annual_accounts as account', 'account.id', '=', 'rate.annual_account_id')
            ->where('account.employee_id', $employee->id)->where('account.leave_year', $year)
            ->where('rate.effective_from', $promotionDate)->first(['rate.id', 'rate.annual_rate_units']);
        $matchingCap = $promotionCap !== null && (int) $promotionCap->annual_rate_units === (int) $new['annual_half_day_units'];
        if ($requireCap && ! $matchingCap) {
            throw new DomainException('Sahkan kadar penuh Tabung jawatan baharu pada tarikh promosi melalui Pelarasan Kenaikan Pangkat dahulu.');
        }

        $calculation = $this->calculator->calculate($year, $promotionDate,
            (int) $old['annual_half_day_units'], (int) $new['annual_half_day_units']);
        $prorated = $calculation['prorated_half_day_units'];
        $adjustment = $prorated - (int) $confirmation->confirmed_half_day_units;
        if ($adjustment <= 0) {
            throw new DomainException('CT-DEC-033 hanya membenarkan top-up apabila kadar promosi meningkatkan kelayakan.');
        }

        $submissionKey = self::adjustmentKey((int) $employee->id, $year, $promotionDate);
        $adjustmentQuery = DB::table('leave_balance_adjustments')->where('submission_key', $submissionKey);
        $existingAdjustment = ($lock ? $adjustmentQuery->lockForUpdate() : $adjustmentQuery)->first();
        if ($existingAdjustment !== null && ((int) $existingAdjustment->employee_id !== (int) $employee->id
            || (int) $existingAdjustment->annual_account_id !== (int) $annual->id || $existingAdjustment->bucket !== 'AL'
            || (int) $existingAdjustment->signed_units !== $adjustment)) {
            throw new DomainException('Rekod pelarasan promosi sedia ada tidak sepadan; semakan HR diperlukan.');
        }

        $summary = null;
        if ($withSummary) {
            [$posted, $pending] = DB::transaction(fn (): array => [
                $this->totals->forAccounts((int) $annual->id, (int) $tabung->id),
                $this->totals->pendingAnnualUnits((int) $annual->id),
            ]);
            $employment = $this->employment($employee, $promotionDate, $lock);
            $summary = [
                'old_position' => $employment['old_position'] ?? $this->positionAt((int) $employee->user_id, $assignments[0]->effective_to),
                'new_position' => $employment['new_position'] ?? $this->positionAt((int) $employee->user_id, $promotionDate),
                'old_category' => $assignments[0]->category_name,
                'new_category' => $assignments[1]->category_name,
                'effective_on' => $promotionDate,
                'old_entitlement_units' => (int) $confirmation->confirmed_half_day_units,
                'prorated_units' => $prorated,
                'adjustment_units' => $adjustment,
                'annual_balance_units' => $posted['annual_half_day_units'],
                'annual_available_units' => $posted['annual_half_day_units'] - $pending,
                'tabung_balance_units' => $posted['tabung_half_day_units'],
                'new_cap_units' => $matchingCap ? (int) $promotionCap->annual_rate_units : null,
            ];
        }

        return ['cap_confirmation_id' => $matchingCap ? (int) $promotionCap->id : null,
            'cap_conflict' => $promotionCap !== null && ! $matchingCap,
            'user_id' => (int) $employee->user_id, 'summary' => $summary, 'year' => $year, 'effective_on' => $promotionDate, 'old_rate_units' => (int) $old['annual_half_day_units'],
            'new_rate_units' => (int) $new['annual_half_day_units'], 'prorated_units' => $prorated,
            'adjustment_units' => $adjustment, 'annual_account_id' => (int) $annual->id,
            'adjustment_status' => $existingAdjustment?->status, 'existing_adjustment_id' => $existingAdjustment === null ? null : (int) $existingAdjustment->id];
    }

    private function positionAt(int $userId, string $date): ?string
    {
        $offices = DB::table('approval_assignments')->where('user_id', $userId)
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->pluck('office_code')->unique()->values();

        return match ($offices->count() === 1 ? $offices[0] : null) {
            'PU' => 'Pengurus Unit',
            'PB' => 'Pengurus Besar',
            'SECRETARY_ALK' => 'Setiausaha ALK',
            default => null,
        };
    }

    public static function isCurrentPromotion(object $row): bool
    {
        return (int) $row->leave_year === now('Asia/Kuala_Lumpur')->year
            && preg_match('/^CT-DEC-033 promosi (\d{4}-\d{2}-\d{2});/', $row->reason, $matches) === 1
            && $row->submission_key === self::adjustmentKey((int) $row->employee_id, (int) $row->leave_year, $matches[1]);
    }

    private static function adjustmentKey(int $employeeId, int $year, string $date): string
    {
        $value = 'promotion-adjustment:'.$employeeId.':'.$year.':'.$date;
        $bytes = substr(sha1('2c7d6c1f-1f99-4e40-bb4f-531a70975a74'.$value, true), 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    private function assertLocal(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new DomainException('Pelarasan kenaikan pangkat hanya tersedia dalam pembangunan tempatan.');
        }
    }
}
