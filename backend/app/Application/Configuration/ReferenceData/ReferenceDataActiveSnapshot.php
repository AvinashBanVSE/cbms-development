<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;

/** An effective reference-data version with its immutable source provenance. */
final readonly class ReferenceDataActiveSnapshot
{
    public function __construct(
        public string $activationReference,
        public ReferenceDataImportBatch $batch,
        public ?int $previousVersion,
        public CanonicalIdentifier $actor,
        public CanonicalIdentifier $requestKey,
        public string $reason,
        public CarbonImmutable $activatedAt,
    ) {}
}
