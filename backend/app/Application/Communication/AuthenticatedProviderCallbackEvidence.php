<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Bounded evidence returned only after a registered provider adapter authenticates its callback. */
final readonly class AuthenticatedProviderCallbackEvidence
{
    public function __construct(
        public string $connectionReference,
        public int $connectionVersion,
        public string $eventReference,
        public string $attemptReference,
        public string $payloadSha256,
        public NotificationDeliveryEvidenceType $evidenceType,
        public ?string $providerReference,
        public CarbonImmutable $observedAt,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $connectionReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@+\/-]{0,299}$/D', $eventReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $attemptReference) !== 1) {
            throw new InvalidArgumentException('Authenticated provider callback evidence is unavailable.');
        }
        if ($connectionVersion < 1 || preg_match('/^[a-f0-9]{64}$/D', $payloadSha256) !== 1
            || ($providerReference !== null
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $providerReference) !== 1)
            || ! in_array($evidenceType, [
                NotificationDeliveryEvidenceType::ProviderAccepted,
                NotificationDeliveryEvidenceType::ProviderRejected,
                NotificationDeliveryEvidenceType::ConfirmedDelivered,
                NotificationDeliveryEvidenceType::ConfirmedNonDelivery,
                NotificationDeliveryEvidenceType::OutcomeUnknown,
                NotificationDeliveryEvidenceType::Conflicting,
            ], true)) {
            throw new InvalidArgumentException('Authenticated provider callback evidence is unavailable.');
        }
        if ($observedAt->greaterThan(CarbonImmutable::now('UTC'))) {
            throw new InvalidArgumentException('Authenticated provider callback time is unavailable.');
        }
        if (in_array($evidenceType, [
            NotificationDeliveryEvidenceType::ProviderAccepted,
            NotificationDeliveryEvidenceType::ProviderRejected,
            NotificationDeliveryEvidenceType::ConfirmedDelivered,
            NotificationDeliveryEvidenceType::ConfirmedNonDelivery,
        ], true) && $providerReference === null) {
            throw new InvalidArgumentException('Authenticated provider callback reference is unavailable.');
        }
    }
}
