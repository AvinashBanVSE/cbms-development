<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;

/** Connects registered purpose rules, exact-scope evidence retrieval and consent evaluation. */
final readonly class NotificationConsentAssessmentService
{
    public function __construct(
        private NotificationConsentPurposeRegistry $purposes,
        private NotificationConsentFactStore $facts,
        private NotificationConsentEvaluator $evaluator,
    ) {}

    public function assess(NotificationConsentScope $scope, CarbonImmutable $at): NotificationConsentEvaluation
    {
        $contract = $this->purposes->require($scope->purpose);
        $facts = $contract->consentRequired ? $this->facts->forScope($scope) : [];

        return $this->evaluator->evaluate($this->purposes, $scope, $facts, $at);
    }
}
