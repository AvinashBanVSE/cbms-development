<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Connects persisted current preference facts to the independent evaluator. */
final readonly class NotificationPreferenceAssessmentService
{
    public function __construct(
        private DatabaseNotificationPreferenceFactStore $facts,
        private NotificationPreferenceEvaluator $evaluator,
    ) {}

    /** @param array<string,list<string>> $applicableScopeReferences */
    public function assess(
        string $recipientAccountReference,
        string $accountContextReference,
        string $purpose,
        string $channel,
        array $applicableScopeReferences = [],
    ): NotificationPreferenceEvaluation {
        return $this->evaluator->evaluate(
            $recipientAccountReference,
            $accountContextReference,
            $purpose,
            $channel,
            $this->facts->currentForAccountContext($recipientAccountReference, $accountContextReference),
            $applicableScopeReferences,
        );
    }
}
