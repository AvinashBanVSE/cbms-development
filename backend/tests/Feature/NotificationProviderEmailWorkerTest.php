<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationDeliveryAttemptState;
use App\Application\Communication\NotificationDeliveryLedger;
use App\Application\Communication\NotificationConsentAssessmentService;
use App\Application\Communication\NotificationConsentEvaluator;
use App\Application\Communication\NotificationConsentFact;
use App\Application\Communication\NotificationConsentFactStore;
use App\Application\Communication\NotificationConsentPurposeContract;
use App\Application\Communication\NotificationConsentPurposeRegistry;
use App\Application\Communication\NotificationProviderEmailDispatchInput;
use App\Application\Communication\NotificationProviderEmailWorker;
use App\Application\Communication\NotificationProviderRouteDispatchAdmission;
use App\Application\Communication\NotificationPreferenceAssessmentService;
use App\Application\Communication\NotificationPreferenceEvaluator;
use App\Application\Communication\NotificationPreferenceFact;
use App\Application\Communication\NotificationPreferenceFactStore;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientDeliveryEligibilityRequest;
use App\Application\Communication\NotificationRecipientDeliveryEligibilityService;
use App\Application\Communication\NotificationRecipientEndpoint;
use App\Application\Communication\NotificationRecipientEndpointReader;
use App\Application\Communication\NotificationConsentScope;
use App\Application\Communication\ProviderAdapterCapability;
use App\Application\Communication\ProviderAdapterDefinition;
use App\Application\Communication\ProviderAdapterRegistry;
use App\Application\Communication\ProviderChannel;
use App\Application\Communication\ProviderEmailAdapter;
use App\Application\Communication\ProviderEmailConnection;
use App\Application\Communication\ProviderEmailCredential;
use App\Application\Communication\ProviderEmailCredentialResolver;
use App\Application\Communication\ProviderEmailSubmission;
use App\Application\Communication\ProviderEmailSubmissionResult;
use App\Application\Communication\ProviderEmailSubmissionState;
use App\Application\Communication\ProviderRouteSelectionCandidate;
use App\Application\Communication\SmtpEmailConnectionSettings;
use App\Application\Communication\SmtpEmailTlsMode;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class NotificationProviderEmailWorkerTest extends TestCase
{
    use DatabaseTransactions;

    public static function invalidHeaderControlValues(): array
    {
        return [
            'sender display name tab' => ["\tCBMS", 'Account Holder', 'Security notice'],
            'recipient display name DEL' => ['CBMS', "Account\x7f Holder", 'Security notice'],
            'subject vertical tab' => ['CBMS', 'Account Holder', "Security\x0b notice"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidHeaderControlValues')]
    public function test_provider_email_submission_rejects_ascii_control_characters_in_header_fields(
        string $senderName,
        string $recipientName,
        string $subject,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Provider Email submission is unavailable.');
        new ProviderEmailSubmission(
            'attempt-reference', 'dispatch-key', 'sender@example.test', $senderName,
            'recipient@example.test', $recipientName, $subject, 'Security notice body.',
        );
    }

    public function test_dispatch_input_rejects_an_email_address_not_bound_to_the_resolved_endpoint(): void
    {
        $this->expectExceptionMessage('Notification provider dispatch endpoint is unavailable or mismatched.');
        $candidate = new NotificationRecipientCandidate(
            'account-recipient', 'main', 'portal.fixture', 'eligibility.fixture',
        );
        new NotificationProviderEmailDispatchInput(
            new ProviderEmailSubmission(
                'attempt-reference', 'dispatch-key', 'sender@example.test', 'CBMS',
                'different-recipient@example.test', 'Account Holder', 'Security notice', 'Security notice body.',
            ),
            $candidate,
            new NotificationRecipientEndpoint(
                $candidate->reference, 'email', 'email-endpoint.'.str_repeat('c', 64), 'resolved-recipient@example.test',
            ),
            $this->deliveryEligibility($candidate, 'email-endpoint.'.str_repeat('c', 64)),
            'route.notification', 1, 'sender.notification',
        );
    }

    public function test_generic_dispatch_binds_the_exact_ledger_snapshot_before_submission(): void
    {
        $adapter = new class implements ProviderEmailAdapter
        {
            public int $calls = 0;

            public function identity(): string
            {
                return 'test.notification_provider';
            }

            public function version(): int
            {
                return 1;
            }

            public function submit(
                ProviderEmailSubmission $submission,
                ProviderEmailConnection $connection,
                ProviderEmailCredential $credential,
            ): ProviderEmailSubmissionResult {
                $this->calls++;

                return new ProviderEmailSubmissionResult(
                    ProviderEmailSubmissionState::AcceptedWithoutDeliveryConfirmation,
                );
            }
        };
        $registry = new ProviderAdapterRegistry;
        $registry->register(new ProviderAdapterDefinition(
            'test.notification_provider',
            1,
            [ProviderChannel::Email->value => [ProviderAdapterCapability::Dispatch]],
            emailAdapter: $adapter,
        ));
        $connectionId = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 3, $connectionId, 7, 'credential.notification', 4,
            'sender.notification',
        );
        $connection = new ProviderEmailConnection(
            'test.notification_provider', 1, $connectionId->value, 7, 'credential.notification', 4,
            new SmtpEmailConnectionSettings('smtp.example.test', 2525, SmtpEmailTlsMode::StartTls),
        );
        $credential = ProviderEmailCredential::smtp('credential.notification', 4, 'test-user', 'test-secret');
        $credentials = new class($credential) implements ProviderEmailCredentialResolver
        {
            public function __construct(private ProviderEmailCredential $credential) {}

            public function resolve(ProviderEmailConnection $connection): ProviderEmailCredential
            {
                return $this->credential;
            }
        };
        $ledger = new NotificationDeliveryLedger;
        $attempt = DB::transaction(function () use ($ledger, $delivery, $actor, $route): CanonicalIdentifier {
            $ledger->materializePending($delivery, null, null, 'account-recipient', 'account.security',
                'email', 'generic-dispatch-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize generic notification', null, null, 'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim generic notification');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare generic notification', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin generic notification');

            return $attempt;
        });
        $submission = new ProviderEmailSubmission(
            'notification-attempt.'.$attempt->value,
            'notification_delivery_'.$delivery->value.'_1',
            'sender@example.test', 'CBMS', 'person@example.test', 'Account Holder',
            'Account security notice', 'Account security notice body.',
        );
        $recipient = new NotificationRecipientCandidate(
            'account-recipient', 'main', 'portal.fixture', 'eligibility.fixture',
        );
        $endpoint = new NotificationRecipientEndpoint(
            $recipient->reference, 'email', 'email-endpoint.'.str_repeat('a', 64), 'person@example.test',
        );
        $input = new NotificationProviderEmailDispatchInput(
            $submission, $recipient, $endpoint,
            $this->deliveryEligibility($recipient, $endpoint->endpointReference, $route->contextId->value),
            $route->route->value, 3, 'sender.notification',
        );

        $startedAt = CarbonImmutable::now('UTC');
        $routeAdmission = $this->routeAdmission();
        (new NotificationProviderEmailWorker($ledger, $registry, $credentials,
            $endpointReader = $this->endpointReader($recipient, $endpoint),
            $this->eligibilityService(assertAdmissionFence: true), $routeAdmission))->dispatch(
            $attempt, 2, 2, $actor, $input, $connection, $actor,
            'submit generic notification',
        );

        self::assertSame(1, $adapter->calls);
        self::assertSame(2, $routeAdmission->calls);
        self::assertSame('test.notification_provider', $routeAdmission->lastSnapshot['adapter_identity']);
        self::assertSame(1, $routeAdmission->lastSnapshot['adapter_version']);
        self::assertSame('sender@example.test', $routeAdmission->lastSnapshot['sender_address']);
        self::assertSame('CBMS', $routeAdmission->lastSnapshot['sender_name']);
        self::assertSame(2, $endpointReader->calls);
        $observedAt = DB::table('communication_notification_delivery_evidence')
            ->where('attempt_id', $attempt->value)->where('evidence_type', 'dispatch_submitted')->value('observed_at');
        self::assertIsString($observedAt);
        self::assertTrue(CarbonImmutable::parse($observedAt)->greaterThanOrEqualTo($startedAt));
        self::assertSame(NotificationDeliveryAttemptState::AwaitingEvidence->value,
            DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
        self::assertSame($endpoint->endpointReference,
            DB::table('communication_notification_attempt_endpoint_bindings')
                ->where('attempt_id', $attempt->value)->value('endpoint_reference'));
    }

    public function test_provider_transport_exception_is_persisted_as_uncertain_without_blind_retry(): void
    {
        $adapter = new class implements ProviderEmailAdapter
        {
            public int $calls = 0;

            public function identity(): string
            {
                return 'test.notification_uncertain_provider';
            }

            public function version(): int
            {
                return 1;
            }

            public function submit(
                ProviderEmailSubmission $submission,
                ProviderEmailConnection $connection,
                ProviderEmailCredential $credential,
            ): ProviderEmailSubmissionResult {
                $this->calls++;

                throw new \RuntimeException('synthetic lost provider response');
            }
        };
        $registry = new ProviderAdapterRegistry;
        $registry->register(new ProviderAdapterDefinition(
            'test.notification_uncertain_provider', 1,
            [ProviderChannel::Email->value => [ProviderAdapterCapability::Dispatch]],
            emailAdapter: $adapter,
        ));
        $actor = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $connectionId = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 3, $connectionId, 7, 'credential.uncertain', 4,
            'sender.uncertain',
        );
        $connection = new ProviderEmailConnection(
            'test.notification_uncertain_provider', 1, $connectionId->value, 7, 'credential.uncertain', 4,
            new SmtpEmailConnectionSettings('smtp.example.test', 2525, SmtpEmailTlsMode::StartTls),
        );
        $credential = ProviderEmailCredential::smtp('credential.uncertain', 4, 'synthetic-user', 'synthetic-secret');
        $credentials = new class($credential) implements ProviderEmailCredentialResolver
        {
            public function __construct(private ProviderEmailCredential $credential) {}

            public function resolve(ProviderEmailConnection $connection): ProviderEmailCredential
            {
                return $this->credential;
            }
        };
        $ledger = new NotificationDeliveryLedger;
        $attempt = DB::transaction(function () use ($ledger, $delivery, $actor, $route): CanonicalIdentifier {
            $ledger->materializePending($delivery, null, null, 'account-recipient', 'account.security',
                'email', 'uncertain-provider-response-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize uncertain provider response', null, null, 'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim uncertain provider response');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor,
                'prepare uncertain provider response', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin uncertain provider response');

            return $attempt;
        });
        $submission = new ProviderEmailSubmission(
            'notification-attempt.'.$attempt->value, 'notification_delivery_'.$delivery->value.'_1',
            'sender@example.test', 'CBMS', 'person@example.test', 'Account Holder',
            'Account security notice', 'Account security notice body.',
        );
        $recipient = new NotificationRecipientCandidate(
            'account-recipient', 'main', 'portal.fixture', 'eligibility.fixture',
        );
        $endpoint = new NotificationRecipientEndpoint(
            $recipient->reference, 'email', 'email-endpoint.'.str_repeat('d', 64), 'person@example.test',
        );
        $input = new NotificationProviderEmailDispatchInput(
            $submission, $recipient, $endpoint,
            $this->deliveryEligibility($recipient, $endpoint->endpointReference, $route->contextId->value),
            $route->route->value, 3, 'sender.uncertain',
        );

        (new NotificationProviderEmailWorker(
            $ledger, $registry, $credentials, $this->endpointReader($recipient, $endpoint),
            $this->eligibilityService(), $this->routeAdmission(),
        ))->dispatch($attempt, 2, 2, $actor, $input, $connection, $actor,
            'persist uncertain provider response');

        self::assertSame(1, $adapter->calls);
        self::assertSame(NotificationDeliveryAttemptState::AwaitingEvidence->value,
            DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
        self::assertSame('outcome_unknown', DB::table('communication_notification_delivery_evidence')
            ->where('attempt_id', $attempt->value)->value('evidence_type'));
    }

    public function test_generic_dispatch_rejects_a_changed_recipient_context_before_endpoint_lookup(): void
    {
        $connectionId = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 3, $connectionId, 7, 'credential.notification', 4,
            'sender.notification',
        );
        $connection = new ProviderEmailConnection(
            'test.notification_provider', 1, $connectionId->value, 7, 'credential.notification', 4,
            new SmtpEmailConnectionSettings('smtp.example.test', 2525, SmtpEmailTlsMode::StartTls),
        );
        $credential = ProviderEmailCredential::smtp('credential.notification', 4, 'test-user', 'test-secret');
        $credentials = new class($credential) implements ProviderEmailCredentialResolver
        {
            public function __construct(private ProviderEmailCredential $credential) {}

            public function resolve(ProviderEmailConnection $connection): ProviderEmailCredential
            {
                return $this->credential;
            }
        };
        $ledger = new NotificationDeliveryLedger;
        $attempt = DB::transaction(function () use ($ledger, $delivery, $actor, $route): CanonicalIdentifier {
            $ledger->materializePending($delivery, null, null, 'account-recipient', 'account.security',
                'email', 'generic-dispatch-binding-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize generic binding', null, null, 'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim generic binding');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare generic binding', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin generic binding');

            return $attempt;
        });
        $submission = new ProviderEmailSubmission(
            'notification-attempt.'.$attempt->value,
            'notification_delivery_'.$delivery->value.'_1',
            'sender@example.test', 'CBMS', 'person@example.test', 'Account Holder',
            'Account security notice', 'Account security notice body.',
        );
        $recipient = new NotificationRecipientCandidate(
            'account-recipient', 'main', 'different.portal.fixture', 'eligibility.fixture',
        );
        $endpoint = new NotificationRecipientEndpoint(
            $recipient->reference, 'email', 'email-endpoint.'.str_repeat('b', 64), 'person@example.test',
        );
        $input = new NotificationProviderEmailDispatchInput(
            $submission, $recipient, $endpoint,
            $this->deliveryEligibility($recipient, $endpoint->endpointReference, $route->contextId->value),
            $route->route->value, 3, 'sender.notification',
        );

        $endpointReader = $this->endpointReader($recipient, $endpoint);
        try {
            (new NotificationProviderEmailWorker($ledger, new ProviderAdapterRegistry, $credentials,
                $endpointReader, $this->eligibilityService(), $this->routeAdmission()))->dispatch(
                $attempt, 2, 2, $actor, $input, $connection, $actor,
                'reject changed recipient context',
            );
            self::fail('Generic dispatch accepted a changed recipient context.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Notification provider recipient eligibility scope is unavailable or stale.',
                $exception->getMessage(),
            );
        }

        self::assertSame(0, $endpointReader->calls);
    }

    private function routeAdmission(): TestNotificationProviderRouteDispatchAdmission
    {
        return new TestNotificationProviderRouteDispatchAdmission;
    }

    private function endpointReader(
        NotificationRecipientCandidate $expectedCandidate,
        NotificationRecipientEndpoint $endpoint,
    ): NotificationRecipientEndpointReader {
        return new class($expectedCandidate, $endpoint) implements NotificationRecipientEndpointReader
        {
            public int $calls = 0;

            public function __construct(
                private NotificationRecipientCandidate $expectedCandidate,
                private NotificationRecipientEndpoint $endpoint,
            ) {}

            public function verifiedEmailFor(NotificationRecipientCandidate $candidate): ?NotificationRecipientEndpoint
            {
                $this->calls++;

                return $candidate->reference === $this->expectedCandidate->reference ? $this->endpoint : null;
            }
        };
    }

    private function deliveryEligibility(
        NotificationRecipientCandidate $candidate,
        string $endpointReference,
        ?string $businessContextReference = null,
    ): NotificationRecipientDeliveryEligibilityRequest {
        return new NotificationRecipientDeliveryEligibilityRequest(
            $candidate,
            new NotificationConsentScope(
                $candidate->reference, $candidate->contextReference,
                $businessContextReference ?? $candidate->contextReference,
                'sender.notification', 'account.security', 'email', $endpointReference, 'statement.default',
            ),
            [],
            CarbonImmutable::now('UTC')->subDay(),
        );
    }

    private function eligibilityService(bool $assertAdmissionFence = false): NotificationRecipientDeliveryEligibilityService
    {
        $consentFacts = new class implements NotificationConsentFactStore
        {
            public function append(NotificationConsentFact $fact): void {}

            public function forScope(NotificationConsentScope $scope): array
            {
                return [];
            }
        };
        $preferenceFacts = new class($assertAdmissionFence) implements NotificationPreferenceFactStore
        {
            public function __construct(private bool $assertAdmissionFence) {}

            public function append(NotificationPreferenceFact $fact, CanonicalIdentifier $actor, string $reason): int
            {
                throw new InvalidArgumentException('Preference writes are outside the dispatch test.');
            }

            public function currentForAccountContext(string $recipientAccountReference, string $accountContextReference): array
            {
                if ($this->assertAdmissionFence) {
                    SecurityChangeFence::assertHeld();
                }

                return [];
            }
        };

        return new NotificationRecipientDeliveryEligibilityService(
            new NotificationConsentAssessmentService(
                new NotificationConsentPurposeRegistry([
                    new NotificationConsentPurposeContract('account.security', false, 'contract:dispatch-test'),
                ]),
                $consentFacts,
                new NotificationConsentEvaluator,
            ),
            new NotificationPreferenceAssessmentService($preferenceFacts, new NotificationPreferenceEvaluator),
        );
    }
}

final class TestNotificationProviderRouteDispatchAdmission implements NotificationProviderRouteDispatchAdmission
{
    public int $calls = 0;

    /** @var array<string,mixed> */
    public array $lastSnapshot = [];

    public function assertCurrent(array $snapshot, ?ProviderEmailSubmission $submission = null): void
    {
        $this->calls++;
        $this->lastSnapshot = $snapshot;
        if ($submission !== null) {
            $this->lastSnapshot['sender_address'] = $submission->senderAddress;
            $this->lastSnapshot['sender_name'] = $submission->senderName;
        }
    }
}
