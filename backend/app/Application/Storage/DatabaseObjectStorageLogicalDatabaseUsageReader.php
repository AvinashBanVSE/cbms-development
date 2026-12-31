<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Adapts an authoritative logical measurement producer to the aggregate usage
 * contract. The producer owns measurement; this class only enforces exact
 * context binding and the existing usage authorization boundary.
 */
final readonly class DatabaseObjectStorageLogicalDatabaseUsageReader implements ObjectStorageLogicalDatabaseUsageReader
{
    public function __construct(
        private ObjectStorageLogicalDatabaseUsageEvidenceProvider $evidence,
        private ObjectStorageUsageAccessAuthorizer $access,
    ) {}

    public function forContext(
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): ObjectStorageLogicalDatabaseUsageEvidence {
        if (! in_array($contextKind, ['main', 'provider', 'organization', 'unit'], true)
            || $reason === '' || $reason !== trim($reason) || strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Object storage logical database usage request unavailable.');
        }
        $this->access->authorize($contextKind, $context, $actor, $reason);
        $measurement = $this->evidence->evidenceForContext($contextKind, $context, $actor, $reason);
        if ($measurement->contextKind !== $contextKind || $measurement->context->value !== $context->value) {
            throw new InvalidArgumentException('Object storage logical database measurement context mismatch.');
        }
        if ($measurement->measuredAt->greaterThan(CarbonImmutable::now('UTC'))) {
            throw new InvalidArgumentException('Object storage logical database measurement time is unavailable.');
        }
        // Authoritative measurement may involve a separate provider. Revalidate
        // the caller's current scope before disclosing the byte count.
        $this->access->authorize($contextKind, $context, $actor, $reason);

        return $measurement;
    }
}
