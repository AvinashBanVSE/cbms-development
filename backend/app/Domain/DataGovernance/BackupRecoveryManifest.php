<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Provider-neutral, secret-free identity and qualification record for one backup. */
final readonly class BackupRecoveryManifest
{
    /** @param array<array-key, mixed> $dependencyChain */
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
        public ?DateTimeImmutable $expiresAt,
        public string $holdAndEvidenceReference,
        public BackupRecoveryManifestEvidence $evidence,
        public ?BackupRecoveryManifestVerification $verification = null,
    ) {
        if (! self::isSafeRequiredText($scopeReference)
            || ! self::isSafeRequiredText($formatVersion)
            || ! self::isSafeRequiredText($keyReference)
            || ! self::isSafeRequiredText($integrityDigest)
            || ! self::isSafeRequiredText($locationReference)
            || ! self::isSafeRequiredText($holdAndEvidenceReference)
            || $createdAt < $cutoff
            || ($expiresAt !== null && $expiresAt <= $createdAt)
            || ! self::hasValidDependencyChain($dependencyChain)) {
            throw new InvalidArgumentException('Backup recovery manifest identity is incomplete.');
        }

        if ($verification !== null
            && ($verification->verifiedAt < $this->createdAt || ! $verification->passedFor($this->fingerprint()))) {
            throw new InvalidArgumentException('Backup recovery manifest verification is not bound to a passing manifest.');
        }
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->backupId->value,
            $this->scopeReference,
            $this->cutoff->format('Y-m-d\\TH:i:s.uP'),
            $this->dependencyChain,
            $this->formatVersion,
            $this->keyReference,
            $this->integrityDigest,
            $this->locationReference,
            $this->createdAt->format('Y-m-d\\TH:i:s.uP'),
            $this->expiresAt?->format('Y-m-d\\TH:i:s.uP'),
            $this->holdAndEvidenceReference,
            $this->evidence->fingerprint(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function withVerification(BackupRecoveryManifestVerification $verification): self
    {
        if (! $verification->passedFor($this->fingerprint())) {
            throw new InvalidArgumentException('Backup recovery manifest verification did not pass.');
        }

        return new self(
            $this->backupId,
            $this->scopeReference,
            $this->cutoff,
            $this->dependencyChain,
            $this->formatVersion,
            $this->keyReference,
            $this->integrityDigest,
            $this->locationReference,
            $this->createdAt,
            $this->expiresAt,
            $this->holdAndEvidenceReference,
            $this->evidence,
            $verification,
        );
    }

    public function isQualified(): bool
    {
        return $this->evidence->passes()
            && $this->verification !== null
            && $this->verification->passedFor($this->fingerprint());
    }

    private static function isSafeRequiredText(string $value): bool
    {
        return trim($value) !== '' && preg_match('/\p{Cc}/u', $value) === 0;
    }

    /** @param array<array-key, mixed> $dependencyChain */
    private static function hasValidDependencyChain(array $dependencyChain): bool
    {
        if ($dependencyChain === [] || ! array_is_list($dependencyChain)) {
            return false;
        }

        $seen = [];
        foreach ($dependencyChain as $dependency) {
            if (! is_string($dependency) || ! self::isSafeRequiredText($dependency) || isset($seen[$dependency])) {
                return false;
            }
            $seen[$dependency] = true;
        }

        return true;
    }
}
