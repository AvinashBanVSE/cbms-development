<?php

declare(strict_types=1);

namespace App\Application\Support;

use InvalidArgumentException;

/** Server-derived tenant, affected entity and current Primary Service Provider binding. */
final readonly class SupportTicketRoutingEvidence
{
    public function __construct(
        public string $requesterReference,
        public string $requesterEligibilityEvidenceReference,
        public string $accountContextReference,
        public string $scopeReference,
        public string $affectedEntityReference,
        public string $providerReference,
        public int $providerRelationshipVersion,
    ) {
        foreach ([
            $requesterReference,
            $requesterEligibilityEvidenceReference,
            $accountContextReference,
            $scopeReference,
            $affectedEntityReference,
            $providerReference,
        ] as $reference) {
            if ($reference === '' || trim($reference) !== $reference || strlen($reference) > 150
                || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
                throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
            }
        }
        if ($providerRelationshipVersion < 1) {
            throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
        }
    }
}
