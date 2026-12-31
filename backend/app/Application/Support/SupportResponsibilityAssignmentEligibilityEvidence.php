<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact current desk, queue and optional agent eligibility proof for one ticket assignment. */
final readonly class SupportResponsibilityAssignmentEligibilityEvidence
{
    public function __construct(
        public CanonicalIdentifier $ticket,
        public string $scopeReference,
        public string $currentProviderReference,
        public string $deskReference,
        public string $queueReference,
        public ?string $agentReference,
        public string $evidenceReference,
    ) {
        foreach ([$scopeReference, $currentProviderReference, $deskReference, $queueReference, $evidenceReference] as $value) {
            if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
                || preg_match('/[\r\n\x00]/', $value) === 1) {
                throw new InvalidArgumentException('Support assignment eligibility evidence is unavailable.');
            }
        }
        if ($agentReference !== null && ($agentReference === '' || trim($agentReference) !== $agentReference
            || mb_strlen($agentReference) > 150 || preg_match('/[\r\n\x00]/', $agentReference) === 1)) {
            throw new InvalidArgumentException('Support assignment eligibility evidence is unavailable.');
        }
    }

    /** @param array<string,string|int|null> $ticketSnapshot */
    public function matches(
        array $ticketSnapshot,
        string $deskReference,
        string $queueReference,
        ?string $agentReference,
    ): bool {
        return ($ticketSnapshot['record_type'] ?? null) === 'support_ticket'
            && ($ticketSnapshot['record_id'] ?? null) === $this->ticket->value
            && ($ticketSnapshot['scope_reference'] ?? null) === $this->scopeReference
            && ($ticketSnapshot['current_provider_reference'] ?? null) === $this->currentProviderReference
            && $this->deskReference === $deskReference
            && $this->queueReference === $queueReference
            && $this->agentReference === $agentReference;
    }
}
