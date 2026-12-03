<?php

namespace App\Services\Leave;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/** Calendar-day CT-DEC-033 proration in integer half-day units. */
class PromotionProrataCalculator
{
    /** @return array{old_days:int,new_days:int,year_days:int,prorated_half_day_units:int} */
    public function calculate(int $year, string $effectiveOn, int $oldAnnualUnits, int $newAnnualUnits): array
    {
        $zone = new DateTimeZone('Asia/Kuala_Lumpur');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveOn, $zone);
        if ($year < 1900 || $year > 9999 || $date === false || $date->format('Y-m-d') !== $effectiveOn
            || (int) $date->format('Y') !== $year || $oldAnnualUnits < 1 || $newAnnualUnits < 1) {
            throw new DomainException('Tahun, tarikh promosi dan kadar tahunan mesti sah.');
        }

        $yearStart = new DateTimeImmutable(sprintf('%04d-01-01', $year), $zone);
        $yearEnd = new DateTimeImmutable(sprintf('%04d-12-31', $year), $zone);
        if ($date <= $yearStart) {
            throw new DomainException('Tarikh promosi mesti selepas 1 Januari untuk prorata dua kadar.');
        }
        $yearDays = (int) $yearEnd->format('z') + 1;
        $oldDays = (int) $yearStart->diff($date)->days;
        $newDays = $yearDays - $oldDays;
        $numerator = $oldAnnualUnits * $oldDays + $newAnnualUnits * $newDays;
        $remainder = $numerator % $yearDays;
        if ($remainder * 2 === $yearDays) {
            throw new DomainException('Prorata promosi tepat di tengah dua unit separuh hari memerlukan keputusan pembundaran HR.');
        }

        return ['old_days' => $oldDays, 'new_days' => $newDays, 'year_days' => $yearDays,
            'prorated_half_day_units' => intdiv($numerator * 2 + $yearDays, 2 * $yearDays)];
    }
}
