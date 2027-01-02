<?php

declare(strict_types=1);

namespace App\Application\Installation;

use App\Application\Execution\CanonicalIngress;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Typed, non-secret readiness evidence assembled by an authorized evidence
 * source. It contains references and states only; it never carries secrets,
 * password material, MFA seeds or provider responses.
 */
final readonly class ProtectedInstallationReadinessEvidence
{
    /**
     * @param  list<CanonicalIdentifier>  $ownerIds
     */
    public function __construct(
        public CanonicalIdentifier $target,
        public int $generation,
        public string $operatorReference,
        public CanonicalIngress $ingress,
        public array $ownerIds,
        public CanonicalIdentifier $accountSubject,
        public string $email,
        public string $credentialMode,
        public InstallationReadinessEvidenceState $database,
        public InstallationReadinessEvidenceState $secretManagement,
        public InstallationReadinessEvidenceState $ownerIdentity,
        public InstallationReadinessEvidenceState $accountBinding,
        public InstallationReadinessEvidenceState $emailVerification,
        public InstallationReadinessEvidenceState $credentialEstablishment,
        public InstallationReadinessEvidenceState $mfaEnrollment,
        public InstallationReadinessEvidenceState $providerRoute,
        public InstallationReadinessEvidenceState $sender,
        public InstallationReadinessEvidenceState $configuration,
        public InstallationReadinessEvidenceState $recovery,
        public InstallationReadinessEvidenceState $audit,
        public CarbonImmutable $validUntil,
        public string $databaseReference,
        public string $secretManagerReference,
        public string $providerRouteReference,
        public string $senderReference,
        public string $configurationReference,
        public string $providerPurpose,
        public string $secretId,
        public string $inputFingerprint,
    ) {
        if ($generation < 1 || ! self::safeReference($operatorReference, 150)
            || ! self::safeReference($secretId, 150) || preg_match('/^[a-f0-9]{64}$/D', $inputFingerprint) !== 1
            || ! self::validOwnerIds($ownerIds)
            || count(array_unique(array_map(
                static fn (CanonicalIdentifier $owner): string => $owner->value,
                $ownerIds,
            ))) !== count($ownerIds)
            || trim($email) === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ! self::safeReference($credentialMode, 100)
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $providerPurpose) !== 1) {
            throw new InvalidArgumentException('Protected installation readiness evidence is unavailable.');
        }

        foreach ([
            $databaseReference,
            $secretManagerReference,
            $providerRouteReference,
            $senderReference,
            $configurationReference,
        ] as $reference) {
            if (! self::safeReference($reference, 255)) {
                throw new InvalidArgumentException('Protected installation readiness evidence is unavailable.');
            }
        }
    }

    private static function safeReference(string $value, int $maximumBytes): bool
    {
        return $value !== '' && trim($value) === $value && strlen($value) <= $maximumBytes
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    private static function validOwnerIds(mixed $ownerIds): bool
    {
        return is_array($ownerIds) && array_is_list($ownerIds) && $ownerIds !== []
            && array_filter($ownerIds, static fn (mixed $owner): bool => ! $owner instanceof CanonicalIdentifier) === [];
    }

    /** @return list<InstallationReadinessEvidenceState> */
    public function states(): array
    {
        return [
            $this->database,
            $this->secretManagement,
            $this->ownerIdentity,
            $this->accountBinding,
            $this->emailVerification,
            $this->credentialEstablishment,
            $this->mfaEnrollment,
            $this->providerRoute,
            $this->sender,
            $this->configuration,
            $this->recovery,
            $this->audit,
        ];
    }
}
