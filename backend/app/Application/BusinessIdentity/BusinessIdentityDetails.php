<?php

declare(strict_types=1);

namespace App\Application\BusinessIdentity;

use App\Domain\BusinessIdentity\BusinessKind;
use InvalidArgumentException;

/** Exact Legal and Professional Identity fields accepted at initial business creation. */
final readonly class BusinessIdentityDetails
{
    public function __construct(
        public string $tradingName,
        public ?string $legalName,
        public ?string $legalForm,
    ) {
        self::assertText($tradingName, 255);
        if (($legalName === null) !== ($legalForm === null)) {
            throw new InvalidArgumentException('Business Legal Identity details are incomplete.');
        }
        if ($legalName !== null && $legalForm !== null) {
            self::assertText($legalName, 255);
            self::assertText($legalForm, 100);
        }
    }

    public function assertEligibleFor(BusinessKind $kind): void
    {
        if (! $kind->isUnit() && $this->legalName === null) {
            throw new InvalidArgumentException('Provider and Organization Legal Identity details are required.');
        }
    }

    private static function assertText(string $value, int $maximumLength): void
    {
        if (trim($value) === '' || mb_strlen($value) > $maximumLength || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('Business Identity details are invalid.');
        }
    }
}
