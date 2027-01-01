<?php

declare(strict_types=1);

namespace App\Application\Approval;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Exact request intent before policy resolution; all stored evidence is frozen by the coordinator. */
final readonly class ApprovalRequestInput
{
    /** @param array<string,mixed> $payload */
    public function __construct(
        public string $requestKey,
        public ApprovalResolutionContext $context,
        public array $payload,
        public CarbonImmutable $validFrom,
        public CarbonImmutable $validUntil,
        public string $creatorReference,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $requestKey) !== 1
            || $validUntil->lessThanOrEqualTo($validFrom)
            || trim($creatorReference) === ''
            || strlen($creatorReference) > 150
            || ! mb_check_encoding($creatorReference, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/', $creatorReference) === 1) {
            throw new InvalidArgumentException('Invalid approval request input.');
        }
    }
}
