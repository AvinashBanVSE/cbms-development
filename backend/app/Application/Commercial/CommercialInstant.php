<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use DateTimeImmutable;
use InvalidArgumentException;

/** Group 11.03/11.11. A published term must resolve identically on every read. */
final class CommercialInstant
{
    public static function parse(string $value): DateTimeImmutable
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value, $date)
            || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new InvalidArgumentException('Commercial effective instant is unavailable.');
        }

        return new DateTimeImmutable($value);
    }

    public static function encode(DateTimeImmutable $instant): string
    {
        return $instant->format($instant->format('u') === '000000' ? DATE_ATOM : 'Y-m-d\TH:i:s.uP');
    }
}
