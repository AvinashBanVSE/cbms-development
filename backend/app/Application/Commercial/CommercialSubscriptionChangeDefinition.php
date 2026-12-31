<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Accepted, scheduled terms for one governed subscription change order. */
final readonly class CommercialSubscriptionChangeDefinition
{
    /**
     * @param  array<string,mixed>  $acceptedTerms
     * @param  list<CommercialCapacityVersionBinding>|null  $capacityBindings
     */
    public function __construct(
        public CanonicalIdentifier $currentSubscription,
        public CommercialSubscriptionChangeType $type,
        public array $acceptedTerms,
        public ?DateTimeImmutable $effectiveAt,
        public ?DateTimeImmutable $expiresAt,
        public string $idempotencyKey,
        public ?CommercialSubscriptionDefinition $replacementSubscription = null,
        public ?array $capacityBindings = null,
    ) {
        if ($acceptedTerms === []) {
            throw new InvalidArgumentException('Commercial subscription change terms are unavailable.');
        }
        if ($type === CommercialSubscriptionChangeType::Upgrade && $effectiveAt !== null) {
            throw new InvalidArgumentException('Commercial base upgrade must take effect at execution.');
        }
        if ($type !== CommercialSubscriptionChangeType::Upgrade && $effectiveAt === null) {
            throw new InvalidArgumentException('Commercial subscription change schedule is unavailable.');
        }
        if ($expiresAt !== null && $effectiveAt !== null && $expiresAt <= $effectiveAt) {
            throw new InvalidArgumentException('Commercial subscription change schedule is unavailable.');
        }
        if ($idempotencyKey === '' || trim($idempotencyKey) !== $idempotencyKey || mb_strlen($idempotencyKey) > 150
            || preg_match('/[\r\n\x00]/', $idempotencyKey) === 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Commercial subscription change idempotency key is unavailable.');
        }
        if (in_array($type, [CommercialSubscriptionChangeType::Upgrade, CommercialSubscriptionChangeType::Downgrade], true)
            && ($replacementSubscription === null || $capacityBindings === null)) {
            throw new InvalidArgumentException('Commercial subscription replacement terms are unavailable.');
        }
        if ($type === CommercialSubscriptionChangeType::Downgrade
            && $replacementSubscription->effectiveFrom != $effectiveAt) {
            throw new InvalidArgumentException('Commercial subscription replacement schedule is unavailable.');
        }
    }
}
