<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Immutable grant or withdrawal evidence; a withdrawal may explicitly cover a broader scope. */
final readonly class NotificationConsentFact
{
    public function __construct(
        public NotificationConsentOperation $operation,
        public string $recipientAccountReference,
        public string $accountContextReference,
        public ?string $businessContextReference,
        public ?string $senderIdentityReference,
        public ?string $purpose,
        public ?string $channel,
        public ?string $endpointReference,
        public ?string $statementVersion,
        public CarbonImmutable $effectiveAt,
        public ?CarbonImmutable $validUntil,
        public string $sourceReference,
        public string $evidenceReference,
    ) {
        $scopeValues = [$businessContextReference, $senderIdentityReference, $purpose, $channel,
            $endpointReference, $statementVersion];
        if ($operation === NotificationConsentOperation::Granted && in_array(null, $scopeValues, true)) {
            throw new InvalidArgumentException('Notification consent grant scope is incomplete.');
        }
        if ($operation === NotificationConsentOperation::Withdrawn && $validUntil !== null) {
            throw new InvalidArgumentException('Notification consent withdrawal validity is unavailable.');
        }
        foreach ([$recipientAccountReference, $accountContextReference, $sourceReference, $evidenceReference] as $reference) {
            self::validateReference($reference);
        }
        foreach ($scopeValues as $reference) {
            if ($reference !== null) {
                self::validateReference($reference);
            }
        }
        if ($validUntil !== null && $validUntil->lessThanOrEqualTo($effectiveAt)) {
            throw new InvalidArgumentException('Notification consent validity is unavailable.');
        }
    }

    private static function validateReference(string $reference): void
    {
        if ($reference === '' || trim($reference) !== $reference || mb_strlen($reference) > 150
            || preg_match('/[\r\n\x00]/', $reference) === 1) {
            throw new InvalidArgumentException('Notification consent evidence is unavailable.');
        }
    }
}
