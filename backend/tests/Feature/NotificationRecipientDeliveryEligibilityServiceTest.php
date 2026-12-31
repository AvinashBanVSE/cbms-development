<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationConsentAssessmentService;
use App\Application\Communication\NotificationConsentEvaluator;
use App\Application\Communication\NotificationConsentFact;
use App\Application\Communication\NotificationConsentFactStore;
use App\Application\Communication\NotificationConsentOperation;
use App\Application\Communication\NotificationConsentPurposeContract;
use App\Application\Communication\NotificationConsentPurposeRegistry;
use App\Application\Communication\NotificationConsentScope;
use App\Application\Communication\NotificationPreferenceAssessmentService;
use App\Application\Communication\NotificationPreferenceEvaluator;
use App\Application\Communication\NotificationPreferenceFact;
use App\Application\Communication\NotificationPreferenceFactStore;
use App\Application\Communication\NotificationPreferenceValue;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientDeliveryEligibilityRequest;
use App\Application\Communication\NotificationRecipientDeliveryEligibilityService;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationRecipientDeliveryEligibilityServiceTest extends TestCase
{
    public function test_valid_consent_and_enabled_or_unconfigured_preference_admit_the_candidate(): void
    {
        $candidate = $this->candidate();
        $facts = [$this->consentFact($candidate->reference)];
        $preferenceStore = $this->preferenceStore([]);
        $service = $this->service($facts, $preferenceStore);

        $result = $service->assess($this->request($candidate));

        self::assertTrue($result->eligible);
        self::assertSame('valid_consent', $result->consent->outcome->value);
        self::assertNotNull($result->preference);
        self::assertSame('not_configured', $result->preference->decision->value);
    }

    public function test_missing_consent_blocks_before_preference_facts_are_read(): void
    {
        $candidate = $this->candidate();
        $preferenceStore = $this->preferenceStore([]);
        $service = $this->service([], $preferenceStore);

        $result = $service->assess($this->request($candidate));

        self::assertFalse($result->eligible);
        self::assertSame('no_consent', $result->consent->outcome->value);
        self::assertNull($result->preference);
        self::assertSame(0, $preferenceStore->readCalls);
    }

    public function test_disabled_preference_blocks_candidate_even_with_valid_consent(): void
    {
        $candidate = $this->candidate();
        $preferenceStore = $this->preferenceStore([new NotificationPreferenceFact(
            $candidate->reference, 'portal-1', 'channel', 'email', NotificationPreferenceValue::Disable, 'pref:synthetic',
        )]);
        $service = $this->service([$this->consentFact($candidate->reference)], $preferenceStore);

        $result = $service->assess($this->request($candidate));

        self::assertFalse($result->eligible);
        self::assertSame('valid_consent', $result->consent->outcome->value);
        self::assertSame('disabled', $result->preference?->decision->value);
    }

    public function test_consent_scope_cannot_be_rebound_to_another_account(): void
    {
        $candidate = $this->candidate();
        $request = $this->request($candidate, '018f2b1a-9c10-7abc-8def-0123456789ac');

        $this->expectExceptionMessage('Notification recipient delivery scope is unavailable.');
        $this->service([], $this->preferenceStore([]))->assess($request);
    }

    private function candidate(): NotificationRecipientCandidate
    {
        return new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'main', 'portal-1', 'eligibility:synthetic',
        );
    }

    private function request(NotificationRecipientCandidate $candidate, ?string $consentAccount = null): NotificationRecipientDeliveryEligibilityRequest
    {
        return new NotificationRecipientDeliveryEligibilityRequest(
            $candidate,
            new NotificationConsentScope(
                $consentAccount ?? $candidate->reference, 'portal-1', 'business-1', 'sender-1',
                'account.security', 'email', 'endpoint:1', 'statement:1',
            ),
            ['channel' => ['email']],
            CarbonImmutable::now('UTC'),
        );
    }

    private function consentFact(string $account): NotificationConsentFact
    {
        return new NotificationConsentFact(
            NotificationConsentOperation::Granted,
            $account,
            'portal-1',
            'business-1',
            'sender-1',
            'account.security',
            'email',
            'endpoint:1',
            'statement:1',
            CarbonImmutable::now('UTC')->subMinute(),
            null,
            'source:synthetic',
            'consent:synthetic',
        );
    }

    /** @param list<NotificationConsentFact> $facts */
    private function service(array $facts, NotificationPreferenceFactStore $preferenceStore): NotificationRecipientDeliveryEligibilityService
    {
        $consentStore = new class($facts) implements NotificationConsentFactStore
        {
            public function __construct(private readonly array $facts) {}

            public function append(NotificationConsentFact $fact): void {}

            public function forScope(NotificationConsentScope $scope): array
            {
                return array_values(array_filter($this->facts, static fn (NotificationConsentFact $fact): bool =>
                    $fact->recipientAccountReference === $scope->recipientAccountReference
                    && $fact->accountContextReference === $scope->accountContextReference));
            }
        };
        $consent = new NotificationConsentAssessmentService(
            new NotificationConsentPurposeRegistry([
                new NotificationConsentPurposeContract('account.security', true, 'contract:synthetic'),
            ]),
            $consentStore,
            new NotificationConsentEvaluator,
        );

        return new NotificationRecipientDeliveryEligibilityService(
            $consent,
            new NotificationPreferenceAssessmentService($preferenceStore, new NotificationPreferenceEvaluator),
        );
    }

    /** @param list<NotificationPreferenceFact> $facts */
    private function preferenceStore(array $facts): RecipientEligibilityPreferenceFactStoreFake
    {
        return new RecipientEligibilityPreferenceFactStoreFake($facts);
    }
}

/** @internal Synthetic persisted-fact fixture for the eligibility service tests. */
final class RecipientEligibilityPreferenceFactStoreFake implements NotificationPreferenceFactStore
{
    public int $readCalls = 0;

    /** @param list<NotificationPreferenceFact> $facts */
    public function __construct(private readonly array $facts) {}

    public function append(NotificationPreferenceFact $fact, CanonicalIdentifier $actor, string $reason): int
    {
        throw new InvalidArgumentException('Not used by recipient eligibility test.');
    }

    public function currentForAccountContext(string $recipientAccountReference, string $accountContextReference): array
    {
        $this->readCalls++;

        return array_values(array_filter($this->facts, static fn (NotificationPreferenceFact $fact): bool =>
            $fact->recipientAccountReference === $recipientAccountReference
            && $fact->accountContextReference === $accountContextReference));
    }
}
