<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Records the default offboarding access interval after verified readiness and
 * actual authorized availability. Elapsed time never authorizes copy removal.
 * Group 13: 13.06.R13, R15-R16, R19-R20.
 */
final readonly class OffboardingDownloadWindow
{
    private function __construct(
        public CanonicalIdentifier $packageId,
        public DateTimeImmutable $packageReadyAt,
        public DateTimeImmutable $availableAt,
        public DateTimeImmutable $closesAt,
    ) {}

    public static function open(
        CanonicalIdentifier $packageId,
        DateTimeImmutable $packageReadyAt,
        DateTimeImmutable $actuallyAvailableAt,
        bool $packageVerified,
        bool $recipientAuthorityCurrent,
        bool $authorizedAccessAvailable,
    ): self {
        if (! $packageVerified || ! $recipientAuthorityCurrent || ! $authorizedAccessAvailable
            || $actuallyAvailableAt < $packageReadyAt) {
            throw new InvalidArgumentException('Offboarding download window is not eligible to open.');
        }

        return new self(
            $packageId,
            $packageReadyAt,
            $actuallyAvailableAt,
            $actuallyAvailableAt->modify('+30 days'),
        );
    }

    public function evaluate(
        DateTimeImmutable $at,
        OffboardingWindowCompletionEvidence $evidence,
    ): OffboardingWindowOutcome {
        if (! $evidence->appliesTo($this)) {
            return OffboardingWindowOutcome::AccessUnavailable;
        }
        if (! $evidence->packageRemainsVerified) {
            return OffboardingWindowOutcome::PackageUnverified;
        }
        if (! $evidence->authorizedAvailabilityMaintained) {
            return OffboardingWindowOutcome::AccessUnavailable;
        }
        if ($at < $this->closesAt) {
            return OffboardingWindowOutcome::NotElapsed;
        }

        return OffboardingWindowOutcome::CompletedForFurtherEvaluation;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->packageId->value,
            $this->packageReadyAt->format('Y-m-d\\TH:i:s.uP'),
            $this->availableAt->format('Y-m-d\\TH:i:s.uP'),
            $this->closesAt->format('Y-m-d\\TH:i:s.uP'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
