<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationConsentAssessmentService;
use App\Application\Communication\NotificationConsentEvaluator;
use App\Application\Communication\NotificationConsentFact;
use App\Application\Communication\NotificationConsentFactStore;
use App\Application\Communication\NotificationConsentOutcome;
use App\Application\Communication\NotificationConsentPurposeContract;
use App\Application\Communication\NotificationConsentPurposeRegistry;
use App\Application\Communication\NotificationConsentScope;
use App\Application\Communication\RecoveryNoticePurposeContract;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationConsentAssessmentServiceTest extends TestCase
{
    public function test_required_consent_loads_scope_evidence_and_returns_evaluator_result(): void
    {
        $store = new class implements NotificationConsentFactStore
        {
            public int $reads = 0;

            public function append(NotificationConsentFact $fact): void {}

            public function forScope(NotificationConsentScope $scope): array
            {
                $this->reads++;

                return [];
            }
        };
        $service = new NotificationConsentAssessmentService(
            new NotificationConsentPurposeRegistry([
                new NotificationConsentPurposeContract('purpose:required', true, 'purpose-contract:required'),
            ]),
            $store,
            new NotificationConsentEvaluator,
        );

        $result = $service->assess($this->scope('purpose:required'), CarbonImmutable::parse('2026-12-31T00:00:00Z'));

        self::assertSame(NotificationConsentOutcome::NoConsent, $result->outcome);
        self::assertSame(1, $store->reads);
    }

    public function test_registered_not_required_purpose_does_not_read_consent_records(): void
    {
        $store = new class implements NotificationConsentFactStore
        {
            public function append(NotificationConsentFact $fact): void {}

            public function forScope(NotificationConsentScope $scope): array
            {
                throw new InvalidArgumentException('A not-required purpose must not query consent facts.');
            }
        };
        $service = new NotificationConsentAssessmentService(
            NotificationConsentPurposeRegistry::builtIn(), $store, new NotificationConsentEvaluator,
        );

        $result = $service->assess(
            $this->scope(RecoveryNoticePurposeContract::PURPOSE), CarbonImmutable::parse('2026-12-31T00:00:00Z'),
        );

        self::assertSame(NotificationConsentOutcome::NotRequired, $result->outcome);
        self::assertContains(RecoveryNoticePurposeContract::BASIS_IDENTITY, $result->evidenceReferences);
    }

    public function test_unregistered_purpose_fails_before_reading_any_evidence(): void
    {
        $store = new class implements NotificationConsentFactStore
        {
            public function append(NotificationConsentFact $fact): void {}

            public function forScope(NotificationConsentScope $scope): array
            {
                throw new InvalidArgumentException('Unregistered purpose must fail before storage access.');
            }
        };
        $service = new NotificationConsentAssessmentService(
            NotificationConsentPurposeRegistry::builtIn(), $store, new NotificationConsentEvaluator,
        );

        $this->expectExceptionMessage('Notification consent purpose is unavailable.');
        $service->assess($this->scope('purpose:unregistered'), CarbonImmutable::parse('2026-12-31T00:00:00Z'));
    }

    private function scope(string $purpose): NotificationConsentScope
    {
        return new NotificationConsentScope(
            'account:1', 'main:1', 'org:1', 'sender:1', $purpose, 'email', 'endpoint:1', 'statement:1',
        );
    }
}
