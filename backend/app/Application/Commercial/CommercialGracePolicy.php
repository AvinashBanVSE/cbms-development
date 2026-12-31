<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

/** Accepted, finite Grace terms. Missing fields never acquire a default window. */
final readonly class CommercialGracePolicy
{
    /** @param list<string> $entitlementReferences */
    private function __construct(
        public array $entitlementReferences,
        public DateTimeImmutable $effectiveFrom,
        public DateTimeImmutable $effectiveUntil,
        public bool $trialGraceAllowed,
    ) {}

    /** @param array<string,mixed> $terms */
    public static function fromAcceptedTerms(array $terms, ?DateTimeImmutable $subscriptionUntil): ?self
    {
        $references = CommercialSubscriptionEntitlementPolicy::references($terms, 'grace_entitlement_references');
        $from = $terms['grace_effective_from'] ?? null;
        $until = $terms['grace_effective_until'] ?? null;
        $trialAllowed = $terms['trial_grace_allowed'] ?? false;
        if ($references === null || $subscriptionUntil === null || ! is_string($from) || ! is_string($until)
            || ! is_bool($trialAllowed)) {
            return null;
        }

        try {
            $effectiveFrom = CommercialInstant::parse($from);
            $effectiveUntil = CommercialInstant::parse($until);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if ($effectiveFrom < $subscriptionUntil || $effectiveUntil <= $effectiveFrom) {
            return null;
        }

        return new self($references, $effectiveFrom, $effectiveUntil, $trialAllowed);
    }

    public function contains(CarbonImmutable $at): bool
    {
        return ! $at->lt($this->effectiveFrom) && $at->lt($this->effectiveUntil);
    }
}
