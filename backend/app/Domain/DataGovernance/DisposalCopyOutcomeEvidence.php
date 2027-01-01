<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Minimal immutable factual result for one selected record copy; it stores no payload. */
final readonly class DisposalCopyOutcomeEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public string $targetReference,
        public int $selectedTargetVersion,
        public string $copyReference,
        public string $methodCode,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $observedAt,
        public DisposalOutcome $outcome,
        public string $outcomeEvidenceReference,
        public ?string $verificationEvidenceReference = null,
        public ?DateTimeImmutable $verifiedAt = null,
        public ?string $predecessorOutcomeFingerprint = null,
        public ?string $reconciliationEvidenceReference = null,
    ) {
        if ($selectedTargetVersion < 1
            || $observedAt < $startedAt
            || ! self::isReference($targetReference)
            || ! self::isReference($copyReference)
            || ! self::isReference($outcomeEvidenceReference)
            || ($verificationEvidenceReference !== null && ! self::isReference($verificationEvidenceReference))
            || ($reconciliationEvidenceReference !== null && ! self::isReference($reconciliationEvidenceReference))
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $methodCode) !== 1
            || ($predecessorOutcomeFingerprint !== null
                && preg_match('/^[a-f0-9]{64}$/D', $predecessorOutcomeFingerprint) !== 1)) {
            throw new InvalidArgumentException('Disposal copy outcome evidence is unavailable.');
        }
        $verified = $outcome === DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE;
        if ($verified !== ($verificationEvidenceReference !== null && $verifiedAt !== null)
            || (! $verified && ($verificationEvidenceReference !== null || $verifiedAt !== null))
            || ($verifiedAt !== null && $verifiedAt < $startedAt)
            || ($predecessorOutcomeFingerprint === null && $reconciliationEvidenceReference !== null)) {
            throw new InvalidArgumentException('Disposal copy verification evidence is unavailable.');
        }
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->operationId->value,
            $this->targetReference,
            $this->selectedTargetVersion,
            $this->copyReference,
            $this->methodCode,
            $this->startedAt->format('Y-m-d\\TH:i:s.uP'),
            $this->observedAt->format('Y-m-d\\TH:i:s.uP'),
            $this->outcome->value,
            $this->outcomeEvidenceReference,
            $this->verificationEvidenceReference,
            $this->verifiedAt?->format('Y-m-d\\TH:i:s.uP'),
            $this->predecessorOutcomeFingerprint,
            $this->reconciliationEvidenceReference,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function isReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
