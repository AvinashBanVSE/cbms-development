<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Evaluates consent facts for one exact delivery scope, independently of preference and recipient eligibility. */
final class NotificationConsentEvaluator
{
    /** @param list<NotificationConsentFact> $facts */
    public function evaluate(
        NotificationConsentPurposeRegistry $purposes,
        NotificationConsentScope $scope,
        array $facts,
        CarbonImmutable $at,
    ): NotificationConsentEvaluation {
        if (! array_is_list($facts)) {
            throw new InvalidArgumentException('Notification consent evaluation is unavailable.');
        }
        $contract = $purposes->require($scope->purpose);
        if (! $contract->consentRequired) {
            return new NotificationConsentEvaluation(
                NotificationConsentOutcome::NotRequired, $scope->purpose,
                $scope->recipientAccountReference, $scope->accountContextReference,
                array_values(array_filter([$contract->contractReference, $contract->independentBasisReference])),
            );
        }
        foreach ($facts as $fact) {
            if (! $fact instanceof NotificationConsentFact
                || $fact->recipientAccountReference !== $scope->recipientAccountReference
                || $fact->accountContextReference !== $scope->accountContextReference) {
                throw new InvalidArgumentException('Notification consent evidence is unavailable.');
            }
        }
        if ($facts === []) {
            return $this->result(NotificationConsentOutcome::NoConsent, $scope, []);
        }

        $scopeMatching = array_values(array_filter($facts,
            fn (NotificationConsentFact $fact): bool => $this->matches($fact, $scope)));
        if ($scopeMatching === []) {
            return $this->result(NotificationConsentOutcome::ScopeMismatch, $scope,
                array_map(static fn (NotificationConsentFact $fact): string => $fact->evidenceReference, $facts));
        }

        $now = $at->utc();
        $matching = [];
        foreach ($scopeMatching as $fact) {
            if ($fact->effectiveAt->greaterThan($now)) {
                continue;
            }
            $matching[] = $fact;
        }
        if ($matching === []) {
            return $this->result(NotificationConsentOutcome::NoConsent, $scope,
                array_map(static fn (NotificationConsentFact $fact): string => $fact->evidenceReference, $scopeMatching));
        }

        usort($matching, static fn (NotificationConsentFact $left, NotificationConsentFact $right): int =>
            $left->effectiveAt <=> $right->effectiveAt);
        $latestTime = $matching[array_key_last($matching)]->effectiveAt;
        $latest = array_values(array_filter($matching,
            static fn (NotificationConsentFact $fact): bool => $fact->effectiveAt->equalTo($latestTime)));
        if (count($latest) !== 1) {
            return $this->result(NotificationConsentOutcome::Indeterminate, $scope,
                array_map(static fn (NotificationConsentFact $fact): string => $fact->evidenceReference, $latest));
        }

        $fact = $latest[0];
        $outcome = match ($fact->operation) {
            NotificationConsentOperation::Withdrawn => NotificationConsentOutcome::Withdrawn,
            NotificationConsentOperation::Granted => $fact->validUntil !== null && ! $fact->validUntil->greaterThan($now)
                ? NotificationConsentOutcome::Expired : NotificationConsentOutcome::ValidConsent,
        };

        return $this->result($outcome, $scope, [$fact->evidenceReference]);
    }

    private function matches(NotificationConsentFact $fact, NotificationConsentScope $scope): bool
    {
        return $this->matchesDimension($fact->businessContextReference, $scope->businessContextReference)
            && $this->matchesDimension($fact->senderIdentityReference, $scope->senderIdentityReference)
            && $this->matchesDimension($fact->purpose, $scope->purpose)
            && $this->matchesDimension($fact->channel, $scope->channel)
            && $this->matchesDimension($fact->endpointReference, $scope->endpointReference)
            && $this->matchesDimension($fact->statementVersion, $scope->statementVersion);
    }

    private function matchesDimension(?string $evidence, string $requested): bool
    {
        return $evidence === null || $evidence === $requested;
    }

    /** @param list<string> $evidence */
    private function result(NotificationConsentOutcome $outcome, NotificationConsentScope $scope, array $evidence): NotificationConsentEvaluation
    {
        $evidence = array_values(array_unique($evidence));
        sort($evidence, SORT_STRING);

        return new NotificationConsentEvaluation(
            $outcome, $scope->purpose, $scope->recipientAccountReference, $scope->accountContextReference, $evidence,
        );
    }
}
