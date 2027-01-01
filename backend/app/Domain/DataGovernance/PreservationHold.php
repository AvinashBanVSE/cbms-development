<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Effective preservation obligation; it grants no view, export, or restore access. */
final readonly class PreservationHold
{
    private function __construct(
        public CanonicalIdentifier $holdId,
        public string $caseReference,
        public string $reasonReference,
        public string $purposeReference,
        public string $jurisdictionReference,
        public PreservationHoldScope $scope,
        public DateTimeImmutable $effectiveAt,
        public DateTimeImmutable $reviewAt,
        public string $mandatoryAuditEvidenceReference,
        public ?string $ordinaryApprovalReference,
        public ?string $urgentProtectiveContractReference,
        public PreservationHoldState $state,
    ) {}

    /**
     * Group 13 13.05.R01-R06, R09, R12 and R23; urgent activation requires
     * its registered protective contract and does not fabricate ordinary approval.
     */
    public static function establish(
        CanonicalIdentifier $holdId,
        string $caseReference,
        string $reasonReference,
        string $purposeReference,
        string $jurisdictionReference,
        PreservationHoldScope $scope,
        DateTimeImmutable $effectiveAt,
        DateTimeImmutable $reviewAt,
        PreservationHoldCreationEvidence $evidence,
    ): self {
        if (! self::validReference($caseReference)
            || ! self::validReference($reasonReference)
            || ! self::validReference($purposeReference)
            || ! self::validReference($jurisdictionReference)
            || $reviewAt <= $effectiveAt
            || $reviewAt > $effectiveAt->modify('+90 days')
            || ! $evidence->permitsEffectiveHoldFor(
                $holdId,
                $caseReference,
                $reasonReference,
                $purposeReference,
                $jurisdictionReference,
                $scope,
                $effectiveAt,
                $reviewAt,
            )) {
            throw new InvalidArgumentException('Preservation hold is not eligible to become effective.');
        }

        return new self(
            $holdId,
            $caseReference,
            $reasonReference,
            $purposeReference,
            $jurisdictionReference,
            $scope,
            $effectiveAt,
            $reviewAt,
            $evidence->mandatoryAuditEvidenceReference,
            $evidence->ordinaryApprovalReference,
            $evidence->urgentProtectiveContractReference,
            PreservationHoldState::Active,
        );
    }

    private static function validReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
