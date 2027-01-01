<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Exact-operation evidence for closure, preservation, obligation and independent-lifecycle prerequisites. */
final readonly class BusinessClosureReadinessEvidence
{
    public function __construct(
        public CanonicalIdentifier $businessId,
        public CanonicalIdentifier $operationId,
        public int $expectedVersion,
        public DateTimeImmutable $effectiveAt,
        public ?bool $committedValidEntity,
        public ?bool $currentAuthorityVerified,
        public ?bool $applicableApprovalResolved,
        public ?bool $preservationAndObligationsResolvedOrPreserved,
        public ?bool $pendingCreationAndVerificationFenced,
        public ?bool $identityOwnershipAndHistoryPreserved,
        public ?bool $externalOutcomesReconciled,
        public ?bool $independentLifecyclesPreserved,
        public ?bool $mappingAndCounterpartyBoundariesPreserved,
        public string $evidenceReference,
        public ?string $approvalReference = null,
    ) {}

    public function passesFor(
        CanonicalIdentifier $businessId,
        CanonicalIdentifier $operationId,
        int $expectedVersion,
        DateTimeImmutable $effectiveAt,
        ?string $approvalReference,
    ): bool {
        return $this->businessId->value === $businessId->value
            && $this->operationId->value === $operationId->value
            && $this->expectedVersion === $expectedVersion
            && $this->effectiveAt == $effectiveAt
            && $this->approvalReference === $approvalReference
            && ($approvalReference === null
                || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $approvalReference) === 1)
            && $this->committedValidEntity === true
            && $this->currentAuthorityVerified === true
            && $this->applicableApprovalResolved === true
            && $this->preservationAndObligationsResolvedOrPreserved === true
            && $this->pendingCreationAndVerificationFenced === true
            && $this->identityOwnershipAndHistoryPreserved === true
            && $this->externalOutcomesReconciled === true
            && $this->independentLifecyclesPreserved === true
            && $this->mappingAndCounterpartyBoundariesPreserved === true
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->evidenceReference) === 1;
    }
}
