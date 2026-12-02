<?php

namespace App\Services\Leave;

use DomainException;
use stdClass;

/** CT-DEC-036: date is explicitly confirmed by HR, never inferred from probation. */
class NewHireEntitlementEligibility
{
    public function __construct(private readonly AnnualEntitlementCalculator $calculator, private readonly TabungCapacity $capacity) {}

    public function assertConfirmation(stdClass $employee, int $year, int $units, int $annualUnits, string $effectiveOn): void
    {
        $boundary = sprintf('%04d-01-01', $year);
        if ($employee->service_start <= $boundary || substr($employee->service_start, 0, 4) !== (string) $year
            || substr($effectiveOn, 0, 4) !== (string) $year || $effectiveOn < $employee->service_start
            || $employee->confirmation_date === null || $effectiveOn < $employee->confirmation_date
            || ($employee->service_end !== null && $employee->service_end <= sprintf('%04d-12-31', $year))) {
            throw new DomainException('Pekerja baharu dalam tahun yang sama, tarikh disahkan jawatan dan tarikh kelayakan HR yang sah diperlukan. Kes penamatan atau probation memerlukan semakan HR.');
        }
        $result = $this->calculator->calculate($employee->service_start, $employee->service_end, $year, $annualUnits);
        if ($result['calculation_type'] !== 'NEW_HIRE' || ! $result['can_use_for_confirmation']
            || $result['prorated_half_day_units'] !== $units) {
            throw new DomainException('Kelayakan prorata tidak sepadan dengan pengiraan server.');
        }
    }

    public function assertDue(stdClass $employee, stdClass $confirmation, string $today): void
    {
        if ($confirmation->eligibility_effective_on === null || $confirmation->prorata_annual_units === null
            || (int) $confirmation->leave_year !== (int) substr($today, 0, 4)
            || $confirmation->eligibility_effective_on > $today) {
            throw new DomainException('Tarikh kelayakan prorata yang disahkan belum tiba atau tidak lengkap.');
        }
        $this->assertConfirmation($employee, (int) $confirmation->leave_year, (int) $confirmation->confirmed_half_day_units,
            (int) $confirmation->prorata_annual_units, $confirmation->eligibility_effective_on);
        if ($employee->service_end !== null && $employee->service_end < $today) {
            throw new DomainException('Perkhidmatan telah tamat; semakan HR diperlukan.');
        }
        $cap = $this->capacity->confirmedCapAt((int) $employee->id, (int) $confirmation->leave_year, $confirmation->eligibility_effective_on);
        if ($cap !== (int) $confirmation->prorata_annual_units) {
            throw new DomainException('Sahkan had penuh Tabung yang sepadan pada tarikh kelayakan sebelum mengkreditkan AL.');
        }
    }
}
