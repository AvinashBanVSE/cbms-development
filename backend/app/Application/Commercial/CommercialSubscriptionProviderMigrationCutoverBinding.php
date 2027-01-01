<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Binds a commercial subscription cutover to exact source, target and migration outcome evidence. */
final readonly class CommercialSubscriptionProviderMigrationCutoverBinding
{
    public function __construct(
        public CanonicalIdentifier $sourceSubscription,
        public int $sourceRevision,
        public string $sourceCommercialAccountReference,
        public string $sourceTermsFingerprint,
        public CanonicalIdentifier $targetSubscription,
        public int $targetRevision,
        public string $targetCommercialAccountReference,
        public string $targetTermsFingerprint,
        public CanonicalIdentifier $migrationOperation,
        public string $migrationContinuityEvidenceReference,
        public string $outcomeEvidenceReference,
        public string $acceptanceReference,
        public DateTimeImmutable $effectiveAt,
        public CanonicalIdentifier $actor,
    ) {
        foreach ([$sourceCommercialAccountReference, $targetCommercialAccountReference] as $account) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $account) !== 1) {
                throw new InvalidArgumentException('Commercial provider migration cutover is unavailable.');
            }
        }
        foreach ([$migrationContinuityEvidenceReference, $outcomeEvidenceReference, $acceptanceReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Commercial provider migration cutover is unavailable.');
            }
        }
        if ($sourceRevision < 1 || $targetRevision < 1
            || $sourceSubscription->value === $targetSubscription->value
            || $sourceCommercialAccountReference === $targetCommercialAccountReference
            || preg_match('/^[a-f0-9]{64}$/D', $sourceTermsFingerprint) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $targetTermsFingerprint) !== 1) {
            throw new InvalidArgumentException('Commercial provider migration cutover is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'source_subscription_id' => $this->sourceSubscription->value,
            'source_revision' => $this->sourceRevision,
            'source_commercial_account_reference' => $this->sourceCommercialAccountReference,
            'source_terms_fingerprint' => $this->sourceTermsFingerprint,
            'target_subscription_id' => $this->targetSubscription->value,
            'target_revision' => $this->targetRevision,
            'target_commercial_account_reference' => $this->targetCommercialAccountReference,
            'target_terms_fingerprint' => $this->targetTermsFingerprint,
            'migration_operation_id' => $this->migrationOperation->value,
            'migration_continuity_evidence_reference' => $this->migrationContinuityEvidenceReference,
            'outcome_evidence_reference' => $this->outcomeEvidenceReference,
            'acceptance_reference' => $this->acceptanceReference,
            'effective_at' => CommercialInstant::encode($this->effectiveAt),
            'actor_reference' => $this->actor->value,
        ];
    }
}
