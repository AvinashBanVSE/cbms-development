<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class CommercialProviderAgreementSelection
{
    public function __construct(
        public string $agreementReference,
        public int $agreementVersion,
        public CommercialProviderAgreementDefinition $definition,
        public DateTimeImmutable $effectiveFrom,
        public ?DateTimeImmutable $effectiveUntil,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,149}$/D', $agreementReference) !== 1
            || $agreementVersion < 1
            || $effectiveFrom->format('U.u') !== $definition->effectiveFrom->format('U.u')
            || ! self::sameInstant($effectiveUntil, $definition->effectiveUntil)) {
            throw new InvalidArgumentException('Commercial provider agreement selection is unavailable.');
        }
    }

    private static function sameInstant(?DateTimeImmutable $left, ?DateTimeImmutable $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }

        return $left->format('U.u') === $right->format('U.u');
    }
}
