<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Provider-neutral, secret-free identity and qualification record for one backup. */
final readonly class BackupRecoveryManifest
{
    /** @param list<string> $dependencyChain */
    public function __construct(
        public CanonicalIdentifier $backupId,
        public string $scopeReference,
        public DateTimeImmutable $cutoff,
        public array $dependencyChain,
        public string $formatVersion,
        public string $keyReference,
        public string $integrityDigest,
        public string $locationReference,
        public DateTimeImmutable $createdAt,
        public string $holdAndEvidenceReference,
        public BackupRecoveryManifestEvidence $evidence,
    ) {
        if (trim($scopeReference) === ''
            || trim($formatVersion) === ''
            || trim($keyReference) === ''
            || trim($integrityDigest) === ''
            || trim($locationReference) === ''
            || trim($holdAndEvidenceReference) === ''
            || $dependencyChain === []
            || array_filter($dependencyChain, static fn (string $dependency): bool => trim($dependency) === '') !== []) {
            throw new InvalidArgumentException('Backup recovery manifest identity is incomplete.');
        }
    }

    public function isQualified(): bool
    {
        return $this->evidence->passes();
    }
}
