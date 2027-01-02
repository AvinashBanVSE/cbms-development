<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Immutable initial Pending work identity; execution authority is rechecked at claim. */
final readonly class ControlledGovernanceWork
{
    /** @var list<string> */
    public array $versionReferences;

    /** @param array<array-key, mixed> $versionReferences */
    public function __construct(
        public CanonicalIdentifier $workId,
        public CanonicalIdentifier $logicalOperationId,
        public GovernanceWorkKind $kind,
        public GovernanceWorkScope $sourceScope,
        public ?GovernanceWorkScope $targetScope,
        public string $selectionFingerprint,
        public string $authorityEvidenceReference,
        array $versionReferences,
        public DateTimeImmutable $sourceCutoff,
        public ?DateTimeImmutable $dueAt,
        public ?DateTimeImmutable $expiresAt,
    ) {
        if ($workId->value === $logicalOperationId->value
            || preg_match('/^[a-f0-9]{64}$/D', $selectionFingerprint) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $authorityEvidenceReference) !== 1
            || $versionReferences === []
            || ! array_is_list($versionReferences)
            || ($dueAt !== null && $expiresAt !== null && $expiresAt < $dueAt)) {
            throw new InvalidArgumentException('Governance work contract unavailable.');
        }

        $seen = [];
        foreach ($versionReferences as $reference) {
            if (! is_string($reference)
                || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1
                || isset($seen[$reference])) {
                throw new InvalidArgumentException('Governance work version references unavailable.');
            }
            $seen[$reference] = true;
        }
        $this->versionReferences = $versionReferences;
    }

    public function initialState(): ControlledGovernanceWorkState
    {
        return ControlledGovernanceWorkState::Pending;
    }

    public function initialVersion(): int
    {
        return 1;
    }
}
