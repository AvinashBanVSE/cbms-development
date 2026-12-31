<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Exact-account decision and source references; it does not establish consent or recipient eligibility. */
final readonly class NotificationPreferenceEvaluation
{
    /** @param list<string> $evidenceReferences */
    public function __construct(
        public string $recipientAccountReference,
        public string $accountContextReference,
        public string $purpose,
        public string $channel,
        public NotificationPreferenceDecision $decision,
        public array $evidenceReferences,
    ) {}
}
