<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Exact pair, recipient, validity and concurrency metadata for one mapping record. */
final readonly class BusinessMappingRecord
{
    public function __construct(
        public CanonicalIdentifier $id,
        public BusinessMappingPair $pair,
        public CanonicalIdentifier $initiatorId,
        public CanonicalIdentifier $recipientId,
        public BusinessMappingState $state,
        public DateTimeImmutable $expiresAt,
        public int $version,
        public ?CanonicalIdentifier $lastLifecycleOperationId = null,
        public ?CanonicalIdentifier $parentCausationOperationId = null,
    ) {
        $isDistributorInitiator = $initiatorId->value === $pair->distributorId->value;
        $isShopInitiator = $initiatorId->value === $pair->shopId->value;
        $isOtherRecipient = $recipientId->value === $pair->distributorId->value ||
            $recipientId->value === $pair->shopId->value;
        if ($version < 1 || ! ($isDistributorInitiator || $isShopInitiator) ||
            ! $isOtherRecipient || $initiatorId->value === $recipientId->value) {
            throw new InvalidArgumentException('Mapping endpoints or version are invalid.');
        }
    }
}
