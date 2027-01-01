<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Immutable pre-materialization export selection; contains no payload or provider locator. */
final readonly class CustomerExportRequestPlan
{
    /** @param list<string> $selectedTypeIds */
    public function __construct(
        public CanonicalIdentifier $operationId,
        public string $authorizedContext,
        public string $scopeReference,
        public string $schemaVersion,
        public array $selectedTypeIds,
        public DateTimeImmutable $sourceCutoff,
        public string $selectionFingerprint,
        public string $authorityEvidenceReference,
        public string $auditEvidenceReference,
    ) {}
}
