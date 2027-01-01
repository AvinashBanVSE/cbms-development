<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\RoleOwner;
use App\Application\Communication\EvidenceBackedNotificationPolicyApplicabilityResolver;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationEventOccurrence;
use App\Application\Communication\NotificationPolicyApplicabilityEvidence;
use App\Application\Communication\NotificationPolicyApplicabilityEvidenceReader;
use App\Application\Communication\NotificationPolicyConfiguration;
use App\Application\Communication\NotificationPolicyRuntimeSelection;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EvidenceBackedNotificationPolicyApplicabilityResolverTest extends TestCase
{
    public function test_exact_authoritative_applicability_evidence_returns_its_decision(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $policy = $this->dynamicPolicy($policy);
        $reader = new class($this->evidence($policy, $occurrence, true)) implements NotificationPolicyApplicabilityEvidenceReader
        {
            public function __construct(private NotificationPolicyApplicabilityEvidence $evidence) {}

            public function forPolicyOccurrence(NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence): ?NotificationPolicyApplicabilityEvidence
            {
                return $this->evidence;
            }
        };

        self::assertTrue((new EvidenceBackedNotificationPolicyApplicabilityResolver($reader))
            ->isApplicable($policy, $occurrence));
    }

    public function test_authoritative_out_of_scope_decision_returns_false_without_fallback(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $policy = $this->dynamicPolicy($policy);
        $reader = new class($this->evidence($policy, $occurrence, false)) implements NotificationPolicyApplicabilityEvidenceReader
        {
            public function __construct(private NotificationPolicyApplicabilityEvidence $evidence) {}

            public function forPolicyOccurrence(NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence): ?NotificationPolicyApplicabilityEvidence
            {
                return $this->evidence;
            }
        };

        self::assertFalse((new EvidenceBackedNotificationPolicyApplicabilityResolver($reader))
            ->isApplicable($policy, $occurrence));
    }

    public function test_mismatched_or_missing_membership_evidence_fails_closed(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $policy = $this->dynamicPolicy($policy);
        $reader = new class($this->evidence($policy, $occurrence, true,
            occurrenceId: CanonicalIdentifier::generate())) implements NotificationPolicyApplicabilityEvidenceReader
        {
            public function __construct(private NotificationPolicyApplicabilityEvidence $evidence) {}

            public function forPolicyOccurrence(NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence): ?NotificationPolicyApplicabilityEvidence
            {
                return $this->evidence;
            }
        };

        try {
            (new EvidenceBackedNotificationPolicyApplicabilityResolver($reader))->isApplicable($policy, $occurrence);
            self::fail('Evidence for another occurrence must not authorize applicability.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Notification policy applicability authority is unavailable.', $exception->getMessage());
        }

        $missing = new class implements NotificationPolicyApplicabilityEvidenceReader
        {
            public function forPolicyOccurrence(NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence): ?NotificationPolicyApplicabilityEvidence
            {
                return null;
            }
        };
        $this->expectExceptionMessage('Notification policy applicability authority is unavailable.');
        (new EvidenceBackedNotificationPolicyApplicabilityResolver($missing))->isApplicable($policy, $occurrence);
    }

    public function test_future_dated_applicability_evidence_fails_closed(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $policy = $this->dynamicPolicy($policy);
        $reader = new class($this->evidence($policy, $occurrence, true,
            evaluatedAt: CarbonImmutable::now('UTC')->addHour())) implements NotificationPolicyApplicabilityEvidenceReader
        {
            public function __construct(private NotificationPolicyApplicabilityEvidence $evidence) {}

            public function forPolicyOccurrence(NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence): ?NotificationPolicyApplicabilityEvidence
            {
                return $this->evidence;
            }
        };

        try {
            (new EvidenceBackedNotificationPolicyApplicabilityResolver($reader))->isApplicable($policy, $occurrence);
            self::fail('Future-dated applicability evidence was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Notification policy applicability authority is unavailable.', $exception->getMessage());
        }
    }

    public function test_applicability_evidence_reference_rejects_control_bytes(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        foreach (["membership\x01evidence", "membership\x7Fevidence"] as $reference) {
            try {
                new NotificationPolicyApplicabilityEvidence(
                    $policy->policyId, $policy->versionId, $policy->effectiveGeneration, $occurrence->id,
                    $occurrence->context['type'], $occurrence->context['reference'],
                    $policy->configuration->applicability, true, $reference,
                    $occurrence->occurredAt->addSeconds(1),
                );
                self::fail('A control byte was accepted in notification applicability evidence reference.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification policy applicability evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_applicability_evidence_for_another_generation_or_context_fails_closed(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $policy = $this->dynamicPolicy($policy);
        $evidence = $this->evidence($policy, $occurrence, true);
        $reader = new class($evidence) implements NotificationPolicyApplicabilityEvidenceReader
        {
            public function __construct(private NotificationPolicyApplicabilityEvidence $evidence) {}

            public function forPolicyOccurrence(NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence): ?NotificationPolicyApplicabilityEvidence
            {
                return $this->evidence;
            }
        };
        $resolver = new EvidenceBackedNotificationPolicyApplicabilityResolver($reader);
        $newGeneration = new NotificationPolicyRuntimeSelection(
            $policy->policyId, $policy->versionId, $policy->configuration, $policy->eventDefinition,
            $policy->policyRevision, $policy->policyVersionRevision, $policy->effectiveGeneration + 1,
        );
        $otherContext = new NotificationEventOccurrence(
            $occurrence->id, $occurrence->definitionId, $occurrence->definitionRevision,
            $occurrence->code, $occurrence->source, $occurrence->producer, $occurrence->purpose,
            $occurrence->definition,
            ['type' => $occurrence->context['type'], 'reference' => '018f2b1a-9c10-7abc-8def-0123456789ac'],
            $occurrence->payload, $occurrence->occurredAt, $occurrence->outcome,
            $occurrence->relatedRecordReference, $occurrence->actorReference,
        );

        foreach ([[$newGeneration, $occurrence], [$policy, $otherContext]] as [$candidatePolicy, $candidateOccurrence]) {
            try {
                $resolver->isApplicable($candidatePolicy, $candidateOccurrence);
                self::fail('Applicability evidence for another generation or context was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification policy applicability authority is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_selected_and_snapshot_targets_apply_only_to_exact_configured_entities(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $entity = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $occurrence = new NotificationEventOccurrence($occurrence->id, $occurrence->definitionId,
            $occurrence->definitionRevision, $occurrence->code, $occurrence->source, $occurrence->producer,
            $occurrence->purpose, $occurrence->definition, ['type' => 'support.ticket', 'reference' => $entity],
            $occurrence->payload, $occurrence->occurredAt, $occurrence->outcome,
            $occurrence->relatedRecordReference, $occurrence->actorReference);
        $reader = new class implements NotificationPolicyApplicabilityEvidenceReader
        {
            public function forPolicyOccurrence(NotificationPolicyRuntimeSelection $policy,
                NotificationEventOccurrence $occurrence): ?NotificationPolicyApplicabilityEvidence
            {
                throw new InvalidArgumentException('Exact selected targets do not require membership expansion.');
            }
        };
        $resolver = new EvidenceBackedNotificationPolicyApplicabilityResolver($reader);
        foreach (['selected_entities', 'current_snapshot'] as $mode) {
            $configured = $this->configuredEntityPolicy($policy, $entity, $mode);
            self::assertTrue($resolver->isApplicable($configured, $occurrence));
            $outOfScope = new NotificationEventOccurrence($occurrence->id, $occurrence->definitionId,
                $occurrence->definitionRevision, $occurrence->code, $occurrence->source, $occurrence->producer,
                $occurrence->purpose, $occurrence->definition, ['type' => 'support.ticket',
                    'reference' => '018f2b1a-9c10-7abc-8def-0123456789ac'], $occurrence->payload,
                $occurrence->occurredAt, $occurrence->outcome, $occurrence->relatedRecordReference,
                $occurrence->actorReference);
            self::assertFalse($resolver->isApplicable($configured, $outOfScope));
        }
    }

    public function test_self_applicability_matches_only_the_exact_policy_owner(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $owner = CanonicalIdentifier::generate();
        $context = ['type' => 'provider', 'reference' => $owner->value];
        $occurrence = new NotificationEventOccurrence($occurrence->id, $occurrence->definitionId,
            $occurrence->definitionRevision, $occurrence->code, $occurrence->source, $occurrence->producer,
            $occurrence->purpose, $occurrence->definition, $context, $occurrence->payload,
            $occurrence->occurredAt, $occurrence->outcome, $occurrence->relatedRecordReference,
            $occurrence->actorReference);
        $configuration = $policy->configuration;
        $configuration = new NotificationPolicyConfiguration($configuration->eventDefinition,
            $configuration->eventDefinitionRevision, $configuration->purpose, ['mode' => 'self'],
            $configuration->governanceMode, $configuration->recipientCapability, $configuration->condition,
            $configuration->channelCatalogue, $configuration->messageTemplate, $configuration->timing,
            $configuration->maximumDeliveryRetries);
        $ownedPolicy = new NotificationPolicyRuntimeSelection($policy->policyId, $policy->versionId,
            $configuration, $policy->eventDefinition, $policy->policyRevision,
            $policy->policyVersionRevision, $policy->effectiveGeneration, new RoleOwner('provider', $owner));
        $resolver = new EvidenceBackedNotificationPolicyApplicabilityResolver;

        self::assertTrue($resolver->isApplicable($ownedPolicy, $occurrence));

        $otherOwnerOccurrence = new NotificationEventOccurrence($occurrence->id, $occurrence->definitionId,
            $occurrence->definitionRevision, $occurrence->code, $occurrence->source, $occurrence->producer,
            $occurrence->purpose, $occurrence->definition, ['type' => 'provider',
                'reference' => CanonicalIdentifier::generate()->value], $occurrence->payload,
            $occurrence->occurredAt, $occurrence->outcome, $occurrence->relatedRecordReference,
            $occurrence->actorReference);
        $childContextOccurrence = new NotificationEventOccurrence($occurrence->id, $occurrence->definitionId,
            $occurrence->definitionRevision, $occurrence->code, $occurrence->source, $occurrence->producer,
            $occurrence->purpose, $occurrence->definition, ['type' => 'organization',
                'reference' => $owner->value], $occurrence->payload,
            $occurrence->occurredAt, $occurrence->outcome, $occurrence->relatedRecordReference,
            $occurrence->actorReference);

        self::assertFalse($resolver->isApplicable($ownedPolicy, $otherOwnerOccurrence));
        self::assertFalse($resolver->isApplicable($ownedPolicy, $childContextOccurrence));
    }

    public function test_self_applicability_fails_closed_without_persisted_policy_owner(): void
    {
        [$policy, $occurrence] = $this->fixtures();
        $configuration = $policy->configuration;
        $configuration = new NotificationPolicyConfiguration($configuration->eventDefinition,
            $configuration->eventDefinitionRevision, $configuration->purpose, ['mode' => 'self'],
            $configuration->governanceMode, $configuration->recipientCapability, $configuration->condition,
            $configuration->channelCatalogue, $configuration->messageTemplate, $configuration->timing,
            $configuration->maximumDeliveryRetries);
        $ownerlessPolicy = new NotificationPolicyRuntimeSelection($policy->policyId, $policy->versionId,
            $configuration, $policy->eventDefinition, $policy->policyRevision,
            $policy->policyVersionRevision, $policy->effectiveGeneration);

        $this->expectExceptionMessage('Notification policy applicability authority is unavailable.');
        (new EvidenceBackedNotificationPolicyApplicabilityResolver)->isApplicable($ownerlessPolicy, $occurrence);
    }

    /** @return array{NotificationPolicyRuntimeSelection,NotificationEventOccurrence} */
    private function fixtures(): array
    {
        $capability = new NotificationRecipientCapabilityContract(
            'support.ticket.participant', 'record', 'support.ticket', 'support.update',
            'current authorized participant', 'current support participation',
        );
        $definition = new NotificationEventDefinitionContract('support', 'support.ticket.updated',
            ['support.ticket'], [], [], [$capability->code], [], ['notification.worker'], ['support.update'],
            'sensitive', [$capability->code => $capability->toArray()]);
        $eventId = CanonicalIdentifier::generate();
        $contextReference = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $occurredAt = CarbonImmutable::now('UTC')->subHour();
        $occurrence = new NotificationEventOccurrence($eventId, CanonicalIdentifier::generate(), 1,
            'support.ticket.updated', 'support', 'support.ticket', 'support.update', $definition,
            ['type' => 'support.ticket', 'reference' => $contextReference], [], $occurredAt, 'success',
            $contextReference, null);
        $configuration = new NotificationPolicyConfiguration($occurrence->definitionId, 1, $occurrence->purpose,
            ['mode' => 'current_snapshot', 'entity_ids' => [$contextReference]], 'independent', $capability->code,
            ['mode' => 'unconditional'], CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'immediate');
        $policy = new NotificationPolicyRuntimeSelection(CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            $configuration, $definition, 2, 3, 4);

        return [$policy, $occurrence];
    }

    private function dynamicPolicy(NotificationPolicyRuntimeSelection $policy): NotificationPolicyRuntimeSelection
    {
        $configuration = $policy->configuration;
        $configuration = new NotificationPolicyConfiguration($configuration->eventDefinition,
            $configuration->eventDefinitionRevision, $configuration->purpose,
            ['mode' => 'current_future_dynamic', 'membership_reference' => '018f2b1a-9c10-7abc-8def-0123456789ab'],
            $configuration->governanceMode, $configuration->recipientCapability, $configuration->condition,
            $configuration->channelCatalogue, $configuration->messageTemplate, $configuration->timing,
            $configuration->maximumDeliveryRetries);

        return new NotificationPolicyRuntimeSelection($policy->policyId, $policy->versionId, $configuration,
            $policy->eventDefinition, $policy->policyRevision, $policy->policyVersionRevision, $policy->effectiveGeneration);
    }

    private function configuredEntityPolicy(
        NotificationPolicyRuntimeSelection $policy,
        string $entity,
        string $mode,
    ): NotificationPolicyRuntimeSelection {
        $configuration = $policy->configuration;
        $configuration = new NotificationPolicyConfiguration($configuration->eventDefinition,
            $configuration->eventDefinitionRevision, $configuration->purpose,
            ['mode' => $mode, 'entity_ids' => [$entity]],
            $configuration->governanceMode, $configuration->recipientCapability, $configuration->condition,
            $configuration->channelCatalogue, $configuration->messageTemplate, $configuration->timing,
            $configuration->maximumDeliveryRetries);

        return new NotificationPolicyRuntimeSelection($policy->policyId, $policy->versionId, $configuration,
            $policy->eventDefinition, $policy->policyRevision, $policy->policyVersionRevision, $policy->effectiveGeneration);
    }

    private function evidence(NotificationPolicyRuntimeSelection $policy, NotificationEventOccurrence $occurrence,
        bool $applicable, ?CanonicalIdentifier $occurrenceId = null,
        ?CarbonImmutable $evaluatedAt = null): NotificationPolicyApplicabilityEvidence
    {
        return new NotificationPolicyApplicabilityEvidence($policy->policyId, $policy->versionId,
            $policy->effectiveGeneration, $occurrenceId ?? $occurrence->id,
            $occurrence->context['type'], $occurrence->context['reference'], $policy->configuration->applicability,
            $applicable, 'membership-evidence:01', $evaluatedAt ?? $occurrence->occurredAt->addSeconds(30));
    }
}
