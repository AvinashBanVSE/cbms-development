<?php

declare(strict_types=1);

namespace App\Application\Communication;

final readonly class NotificationConsentEvaluation
{
    /** @param list<string> $evidenceReferences */
    public function __construct(
        public NotificationConsentOutcome $outcome,
        public string $purpose,
        public string $recipientAccountReference,
        public string $accountContextReference,
        public array $evidenceReferences,
    ) {}
}
