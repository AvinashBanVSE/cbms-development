<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationEventOccurrence;
use App\Application\Communication\FailClosedNotificationPolicyApplicabilityResolver;
use App\Application\Communication\NotificationEventOccurrenceReader;
use App\Application\Communication\NotificationPolicyApplicabilityResolver;
use App\Application\Communication\NotificationPolicyConfiguration;
use App\Application\Communication\NotificationPolicyEffectiveVersionReader;
use App\Application\Communication\NotificationPolicyRuntimeSelection;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectionService;
use App\Application\Communication\RegisteredNotificationRecipientSelectionConsumers;
use App\Application\Communication\NotificationRecipientSelector;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class NotificationRecipientSelectionServiceTest extends TestCase
{
    public function test_delivery_revalidation_resolver_requires_exact_consumer_registration(): void
    {
        $reader = new class implements NotificationEventOccurrenceReader
        {
            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                throw new \InvalidArgumentException('No event should be read during registry construction.');
            }
        };
        $service = new NotificationRecipientSelectionService($reader, new NotificationRecipientSelectorRegistry,
            'notification.worker');
        $registered = new RegisteredNotificationRecipientSelectionConsumers([
            'notification.worker' => $service,
        ]);

        self::assertSame($service, $registered->forConsumer('notification.worker'));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Notification selection consumer is unavailable.');
        $registered->forConsumer('unregistered.worker');
    }

    public function test_selection_request_rejects_an_unregistered_consumer_binding(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Notification recipient selection consumer is unavailable.');

        $this->occurrence()->recipientSelectionRequest(
            $this->capability(), consumerReference: 'unregistered.consumer',
        );
    }

    public function test_active_policy_selects_its_bound_capability_for_matching_occurrence(): void
    {
        $occurrence = $this->occurrence();
        $occurrences = new class($occurrence) implements NotificationEventOccurrenceReader
        {
            public ?string $consumer = null;

            public function __construct(private NotificationEventOccurrence $occurrence) {}

            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                $this->consumer = $consumerReference;

                return $this->occurrence;
            }
        };
        $policyId = CanonicalIdentifier::generate();
        $versionId = CanonicalIdentifier::generate();
        $configuration = new NotificationPolicyConfiguration(
            $occurrence->definitionId, $occurrence->definitionRevision, $occurrence->purpose,
            ['mode' => 'self'], 'independent', $this->capability()->code, ['mode' => 'unconditional'],
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'immediate',
        );
        $runtime = new NotificationPolicyRuntimeSelection(
            $policyId, $versionId, $configuration, $occurrence->definition, 1, 2, 3,
        );
        $independentPolicyId = CanonicalIdentifier::generate();
        $independentRuntime = new NotificationPolicyRuntimeSelection(
            $independentPolicyId, CanonicalIdentifier::generate(), $configuration, $occurrence->definition, 1, 2, 1,
        );
        $policies = new class([$runtime, $independentRuntime]) implements NotificationPolicyEffectiveVersionReader
        {
            public ?string $requestedPolicy = null;

            /** @param list<NotificationPolicyRuntimeSelection> $runtimes */
            public function __construct(private array $runtimes) {}

            public function activeForEvent(CanonicalIdentifier $eventDefinition, int $eventDefinitionRevision,
                string $purpose): array
            {
                return $this->runtimes;
            }

            public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
            {
                $this->requestedPolicy = $policy->value;
                foreach ($this->runtimes as $runtime) {
                    if ($runtime->policyId->value === $policy->value) {
                        return $runtime;
                    }
                }
                throw new \InvalidArgumentException('Test notification policy is unavailable.');
            }

            public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
            {
                foreach ($this->runtimes as $runtime) {
                    if ($runtime->versionId->value === $version->value) {
                        return $runtime;
                    }
                }
                throw new \InvalidArgumentException('Test effective notification policy version is unavailable.');
            }
        };
        $selector = new class implements NotificationRecipientSelector
        {
            public ?NotificationRecipientSelectionRequest $request = null;

            public function family(): string { return 'specific_user'; }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                $this->request = $request;

                return [new NotificationRecipientCandidate('user:01', 'main', 'portal:01', 'trusted-membership:01')];
            }
        };
        $selectors = new NotificationRecipientSelectorRegistry;
        $selectors->registerForCapability($this->capability(), $selector);
        $service = new NotificationRecipientSelectionService(
            $occurrences, $selectors, 'notification.worker', $policies, $this->applicabilityResolver(),
        );

        $result = $service->selectForPolicy($occurrence->id, $policyId);
        $versionBound = $service->selectForPolicyVersion($occurrence->id, $versionId);
        try {
            $service->selectForPolicyVersion($occurrence->id, CanonicalIdentifier::generate());
            self::fail('A non-effective policy version was used for recipient selection.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Test effective notification policy version is unavailable.', $exception->getMessage());
        }

        self::assertSame('notification.worker', $occurrences->consumer);
        self::assertSame($policyId->value, $policies->requestedPolicy);
        self::assertSame($this->capability()->code, $result->capability);
        self::assertSame($this->capability()->code, $versionBound->capability);
        self::assertSame('notification.worker', $result->consumerReference);
        self::assertSame('notification.worker', $versionBound->consumerReference);
        self::assertSame($this->capability()->code, $selector->request?->capability->code);
        self::assertSame('account.security', $selector->request?->purpose);
        $eventSelections = $service->selectForEvent($occurrence->id);
        self::assertCount(2, $eventSelections);
        self::assertSame([$policyId->value, $independentPolicyId->value], array_map(
            static fn (NotificationPolicyRecipientSelection $selection): string => $selection->policy->policyId->value,
            $eventSelections,
        ));
        self::assertSame($this->capability()->code, $eventSelections[0]->recipients->capability);
        self::assertSame($this->capability()->code, $eventSelections[1]->recipients->capability);
        self::assertSame('notification.worker', $service->consumerReference());
        try {
            $service->selectForPolicy($occurrence->id, $policyId, subjectReference: 'subject:caller-supplied');
            self::fail('A caller-supplied subject absent from the durable occurrence was accepted.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'Notification recipient selection facts conflict with the occurrence.',
                $exception->getMessage(),
            );
        }
        $service->assertRecipientStillSelected(
            $occurrence->id, $versionId, 'user:01', 'main', 'portal:01', 'trusted-membership:01',
        );
        try {
            $service->assertRecipientStillSelected(
                $occurrence->id, $versionId, 'user:changed', 'main', 'portal:01', 'trusted-membership:01',
            );
            self::fail('A recipient removed by current selector resolution was accepted at delivery time.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'Notification recipient is no longer selected by its registered consumer.',
                $exception->getMessage(),
            );
        }
        $outOfScope = new NotificationRecipientSelectionService(
            $occurrences, $selectors, 'notification.worker', $policies, $this->applicabilityResolver(false),
        );
        $outOfScopeSelections = $outOfScope->selectForEvent($occurrence->id);
        self::assertSame([[], []], array_map(
            static fn (NotificationPolicyRecipientSelection $selection): array => $selection->recipients->recipients,
            $outOfScopeSelections,
        ));

        $missingSelector = new NotificationRecipientSelectionService(
            $occurrences, new NotificationRecipientSelectorRegistry, 'notification.worker',
            $policies, $this->applicabilityResolver(),
        );
        $this->expectExceptionMessage('Notification recipient selector is unavailable.');
        $missingSelector->selectForPolicy($occurrence->id, $policyId);
    }

    public function test_active_policy_condition_mismatch_returns_no_recipients_without_selector_dispatch(): void
    {
        $capability = $this->capability();
        $definitionId = CanonicalIdentifier::generate();
        $definition = new NotificationEventDefinitionContract('accounts', 'accounts.owner', ['main'], [
            'owner_id' => ['type' => 'text', 'classification' => 'sensitive', 'source' => 'accounts',
                'allowed_purposes' => ['account.security'], 'required' => true],
        ], ['owner_id'], [$capability->code], [], ['notification.worker'], ['account.security'], 'sensitive', [
            $capability->code => $capability->toArray(),
        ]);
        $occurrence = new NotificationEventOccurrence(CanonicalIdentifier::generate(), $definitionId, 2,
            'account.owner.created', 'accounts', 'accounts.owner', 'account.security', $definition,
            ['type' => 'main', 'reference' => 'portal:01'], ['owner_id' => 'owner:01'],
            CarbonImmutable::now(), 'success', null, 'actor:01');
        $occurrences = new class($occurrence) implements NotificationEventOccurrenceReader
        {
            public function __construct(private NotificationEventOccurrence $occurrence) {}

            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                return $this->occurrence;
            }
        };
        $policyId = CanonicalIdentifier::generate();
        $runtime = new NotificationPolicyRuntimeSelection($policyId, CanonicalIdentifier::generate(),
            new NotificationPolicyConfiguration($definitionId, 2, 'account.security', ['mode' => 'self'],
                'independent', $capability->code, ['mode' => 'conditional', 'expression' => [
                    'type' => 'predicate', 'field' => 'owner_id', 'operator' => 'equals', 'value' => 'other-owner',
                ]], CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'immediate'),
            $definition, 1, 2, 1);
        $policies = new class($runtime) implements NotificationPolicyEffectiveVersionReader
        {
            public function __construct(private NotificationPolicyRuntimeSelection $runtime) {}

            public function activeForEvent(CanonicalIdentifier $eventDefinition, int $eventDefinitionRevision,
                string $purpose): array
            {
                return [$this->runtime];
            }

            public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
            {
                return $this->runtime;
            }

            public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
            {
                if ($this->runtime->versionId->value !== $version->value) {
                    throw new \InvalidArgumentException('Test effective notification policy version is unavailable.');
                }
                return $this->runtime;
            }
        };
        $service = new NotificationRecipientSelectionService(
            $occurrences, new NotificationRecipientSelectorRegistry, 'notification.worker', $policies,
            $this->applicabilityResolver(),
        );

        $result = $service->selectForPolicy($occurrence->id, $policyId);

        self::assertSame([], $result->recipients);
        self::assertSame('account.owner.recipient', $result->capability);
    }

    public function test_policy_bound_selection_rejects_an_occurrence_for_another_definition(): void
    {
        $occurrence = $this->occurrence();
        $runtime = new NotificationPolicyRuntimeSelection(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            new NotificationPolicyConfiguration(CanonicalIdentifier::generate(), 2, 'account.security',
                ['mode' => 'self'], 'independent', $this->capability()->code, ['mode' => 'unconditional'],
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'immediate'),
            $occurrence->definition, 1, 2, 1,
        );
        $occurrences = new class($occurrence) implements NotificationEventOccurrenceReader
        {
            public function __construct(private NotificationEventOccurrence $occurrence) {}

            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                return $this->occurrence;
            }
        };
        $policies = new class($runtime) implements NotificationPolicyEffectiveVersionReader
        {
            public function __construct(private NotificationPolicyRuntimeSelection $runtime) {}

            public function activeForEvent(CanonicalIdentifier $eventDefinition, int $eventDefinitionRevision,
                string $purpose): array
            {
                return [$this->runtime];
            }

            public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
            {
                return $this->runtime;
            }

            public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
            {
                if ($this->runtime->versionId->value !== $version->value) {
                    throw new \InvalidArgumentException('Test effective notification policy version is unavailable.');
                }
                return $this->runtime;
            }
        };
        $service = new NotificationRecipientSelectionService(
            $occurrences, new NotificationRecipientSelectorRegistry, 'notification.worker', $policies,
        );

        $this->expectExceptionMessage('Notification occurrence does not match the active policy.');
        $service->selectForPolicy($occurrence->id, CanonicalIdentifier::generate());
    }

    public function test_missing_policy_applicability_authority_fails_closed(): void
    {
        $occurrence = $this->occurrence();
        $runtime = new NotificationPolicyRuntimeSelection(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            new NotificationPolicyConfiguration($occurrence->definitionId, $occurrence->definitionRevision,
                $occurrence->purpose, ['mode' => 'self'], 'independent', $this->capability()->code,
                ['mode' => 'unconditional'], CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'immediate'),
            $occurrence->definition, 1, 1, 1,
        );

        $this->expectExceptionMessage('Notification policy applicability authority is unavailable.');
        (new FailClosedNotificationPolicyApplicabilityResolver)->isApplicable($runtime, $occurrence);
    }

    public function test_recipient_selection_fails_closed_without_policy_applicability_authority(): void
    {
        $occurrence = $this->occurrence();
        $policyId = CanonicalIdentifier::generate();
        $runtime = new NotificationPolicyRuntimeSelection(
            $policyId,
            CanonicalIdentifier::generate(),
            new NotificationPolicyConfiguration(
                $occurrence->definitionId,
                $occurrence->definitionRevision,
                $occurrence->purpose,
                ['mode' => 'self'],
                'independent',
                $this->capability()->code,
                ['mode' => 'unconditional'],
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
                'immediate',
            ),
            $occurrence->definition,
            1,
            1,
            1,
        );
        $occurrences = new class($occurrence) implements NotificationEventOccurrenceReader
        {
            public function __construct(private NotificationEventOccurrence $occurrence) {}

            public function forRegisteredConsumer(
                CanonicalIdentifier $occurrence,
                string $consumerReference,
            ): NotificationEventOccurrence {
                return $this->occurrence;
            }
        };
        $policies = new class($runtime) implements NotificationPolicyEffectiveVersionReader
        {
            public function __construct(private NotificationPolicyRuntimeSelection $runtime) {}

            public function activeForEvent(
                CanonicalIdentifier $eventDefinition,
                int $eventDefinitionRevision,
                string $purpose,
            ): array {
                return [$this->runtime];
            }

            public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
            {
                return $this->runtime;
            }

            public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
            {
                if ($this->runtime->versionId->value !== $version->value) {
                    throw new \InvalidArgumentException('Test effective notification policy version is unavailable.');
                }
                return $this->runtime;
            }
        };
        $service = new NotificationRecipientSelectionService(
            $occurrences,
            new NotificationRecipientSelectorRegistry,
            'notification.worker',
            $policies,
        );

        $this->expectExceptionMessage('Notification policy applicability authority is unavailable.');
        $service->selectForPolicy($occurrence->id, $policyId);
    }

    private function applicabilityResolver(bool $applicable = true): NotificationPolicyApplicabilityResolver
    {
        return new class($applicable) implements NotificationPolicyApplicabilityResolver
        {
            public function __construct(private bool $applicable) {}

            public function isApplicable(
                NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence,
            ): bool {
                return $this->applicable;
            }
        };
    }

    private function occurrence(): NotificationEventOccurrence
    {
        $capability = $this->capability();
        $definition = new NotificationEventDefinitionContract('accounts', 'accounts.owner', ['main'], [
            'owner_id' => ['type' => 'text', 'classification' => 'sensitive', 'source' => 'accounts',
                'allowed_purposes' => ['account.security'], 'required' => true],
        ], [], [$capability->code], [], ['notification.worker'], ['account.security'], 'sensitive', [
            $capability->code => $capability->toArray(),
        ]);

        return new NotificationEventOccurrence(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 2, 'account.owner.created',
            'accounts', 'accounts.owner', 'account.security', $definition,
            ['type' => 'main', 'reference' => 'portal:01'], ['owner_id' => 'owner:01'],
            CarbonImmutable::now(), 'success', null, 'actor:01',
        );
    }

    private function capability(): NotificationRecipientCapabilityContract
    {
        return new NotificationRecipientCapabilityContract(
            'account.owner.recipient', 'specific_user', 'main', 'account.security',
            'verified membership', 'account identity',
        );
    }
}
