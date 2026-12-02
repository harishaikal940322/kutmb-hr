<?php

namespace App\Services\Leave;

use DateTimeImmutable;
use DomainException;
use stdClass;

/** Structured anniversary bounds, not rounded integer years or guessed textual labels. */
class EntitlementServiceBand
{
    public static function assertValid(stdClass $rule): void
    {
        if ($rule->min_service_years === null || $rule->min_inclusive === null
            || $rule->annual_half_day_units === null || (int) $rule->annual_half_day_units < 1
            || (int) $rule->annual_half_day_units > 100000 || (int) $rule->min_service_years < 0
            || (int) $rule->min_service_years > 100
            || ($rule->max_service_years !== null && ($rule->max_inclusive === null
                || (int) $rule->max_service_years > 100
                || (int) $rule->max_service_years < (int) $rule->min_service_years
                || ((int) $rule->max_service_years === (int) $rule->min_service_years && (! $rule->min_inclusive || ! $rule->max_inclusive))))) {
            throw new DomainException('Band perlu kadar positif dan sempadan tempoh perkhidmatan yang sah.');
        }
    }

    public static function overlaps(stdClass $a, stdClass $b): bool
    {
        return ! self::endsBefore($a, $b) && ! self::endsBefore($b, $a);
    }

    private static function endsBefore(stdClass $a, stdClass $b): bool
    {
        if ($a->max_service_years === null) {
            return false;
        }
        $max = (int) $a->max_service_years;
        $min = (int) $b->min_service_years;

        return $max < $min || ($max === $min && (! $a->max_inclusive || ! $b->min_inclusive));
    }

    /** null means an unresolved leap-day anniversary boundary. */
    public static function matches(stdClass $rule, DateTimeImmutable $start, string $asOf): ?bool
    {
        self::assertValid($rule);
        $min = self::compare($start, (int) $rule->min_service_years, $asOf);
        $max = $rule->max_service_years === null ? -1 : self::compare($start, (int) $rule->max_service_years, $asOf);
        if ($min === null || $max === null) {
            return null;
        }

        return ($min > 0 || ($min === 0 && $rule->min_inclusive))
            && ($max < 0 || ($max === 0 && $rule->max_inclusive));
    }

    private static function compare(DateTimeImmutable $start, int $years, string $asOf): ?int
    {
        $anniversary = $start->modify('+'.$years.' years')->format('Y-m-d');
        if ($start->format('m-d') === '02-29' && substr($anniversary, 5) === '03-01'
            && in_array($asOf, [$anniversary, substr($anniversary, 0, 4).'-02-28'], true)) {
            return null;
        }

        return $asOf <=> $anniversary;
    }
}
