<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationEventOccurrence;
use App\Application\Communication\NotificationEventOccurrenceReader;
use App\Application\Communication\NotificationIntentRecipientSelectionWorkflow;
use App\Application\Communication\NotificationIntentState;
use App\Application\Communication\NotificationPolicyChannelBinding;
use App\Application\Communication\NotificationPolicyChannelBindingResolver;
use App\Application\Communication\NotificationPolicyApplicabilityResolver;
use App\Application\Communication\NotificationPolicyConfiguration;
use App\Application\Communication\NotificationPolicyEffectiveVersionReader;
use App\Application\Communication\NotificationPolicyRuntimeSelection;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionService;
use App\Application\Communication\NotificationRecipientSelector;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationScheduleOccurrenceState;
use App\Application\Communication\NotificationTimingLedger;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class NotificationIntentRecipientSelectionWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_claimed_intent_resolves_recipients_from_its_exact_effective_policy_version(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $recipient = CanonicalIdentifier::generate();
        $timing = new NotificationTimingLedger;
        DB::transaction(function () use ($worker, $occurrence, $intent, $version, $recipient, $timing): void {
            $timing->materializeOccurrence($occurrence, $version, 'selection-occurrence',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
                'materialize recipient-selection occurrence');
            $timing->claimOccurrence($occurrence, $worker, CarbonImmutable::now()->addMinute(), 'claim occurrence');
            $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'selection-intent',
                $worker, 'materialize recipient-selection intent');
            $timing->claimIntent($intent, $worker, CarbonImmutable::now()->addMinute(), 'claim intent');

            $workflow = new NotificationIntentRecipientSelectionWorkflow(
                $this->selectionService($occurrence, $version, $recipient),
                $this->channelBindingResolver(),
            );
            $resolved = $workflow->resolve($intent, $worker);

            self::assertSame($intent->value, $resolved->intent->value);
            self::assertSame($occurrence->value, $resolved->occurrence->value);
            self::assertSame($version->value, $resolved->policyVersion->value);
            self::assertSame('account.security', $resolved->purpose);
            self::assertSame('email', $resolved->channel->channel);
            self::assertSame(1, $resolved->channel->generation);
            self::assertSame([$recipient->value], array_map(
                static fn (NotificationRecipientCandidate $candidate): string => $candidate->reference,
                $resolved->recipients->recipients,
            ));
            self::assertSame(NotificationIntentState::Processing->value,
                DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
        });
    }

    public function test_unclaimed_intent_cannot_resolve_recipients(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $timing = new NotificationTimingLedger;
        DB::transaction(function () use ($worker, $occurrence, $intent, $version, $timing): void {
            $timing->materializeOccurrence($occurrence, $version, 'unclaimed-occurrence',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
                'materialize unclaimed occurrence');
            $timing->claimOccurrence($occurrence, $worker, CarbonImmutable::now()->addMinute(), 'claim occurrence');
            $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'unclaimed-intent',
                $worker, 'materialize unclaimed intent');
            $workflow = new NotificationIntentRecipientSelectionWorkflow(
                $this->selectionService($occurrence, $version, CanonicalIdentifier::generate()),
                $this->channelBindingResolver(),
            );

            $this->expectExceptionMessage('Claimed notification intent is unavailable.');
            $workflow->resolve($intent, $worker);
        });
    }

    public function test_database_channel_binding_resolver_rejects_missing_catalogue_inside_transaction(): void
    {
        DB::transaction(function (): void {
            try {
                (new \App\Application\Communication\DatabaseNotificationPolicyChannelBindingResolver)
                    ->current(CanonicalIdentifier::generate());
                self::fail('A missing channel catalogue produced an effective binding.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Active notification policy channel catalogue is unavailable.', $exception->getMessage());
            }
        });
    }

    private function channelBindingResolver(): NotificationPolicyChannelBindingResolver
    {
        return new class implements NotificationPolicyChannelBindingResolver
        {
            public function current(CanonicalIdentifier $catalogue): NotificationPolicyChannelBinding
            {
                return new NotificationPolicyChannelBinding(
                    $catalogue, 'email', CanonicalIdentifier::generate(), 3, 1,
                );
            }
        };
    }

    private function selectionService(
        CanonicalIdentifier $occurrenceId,
        CanonicalIdentifier $versionId,
        CanonicalIdentifier $recipient,
    ): NotificationRecipientSelectionService {
        $capability = new NotificationRecipientCapabilityContract(
            'account.security.recipient', 'specific_user', 'main', 'account.security',
            'active-account', 'account-reference', 'event',
        );
        $definitionId = CanonicalIdentifier::generate();
        $definition = new NotificationEventDefinitionContract('accounts', 'accounts.owner', ['main'], [
            'recipient_id' => ['type' => 'text', 'classification' => 'sensitive', 'source' => 'accounts',
                'allowed_purposes' => ['account.security'], 'required' => true],
        ], ['recipient_id'], [$capability->code], [], ['notification.worker'], ['account.security'], 'sensitive', [
            $capability->code => $capability->toArray(),
        ]);
        $occurrence = new NotificationEventOccurrence($occurrenceId, $definitionId, 1, 'account.owner.created',
            'accounts', 'accounts.owner', 'account.security', $definition,
            ['type' => 'main', 'reference' => 'portal:01'], ['recipient_id' => $recipient->value],
            CarbonImmutable::now(), 'success', null, 'actor:01');
        $occurrences = new class($occurrence) implements NotificationEventOccurrenceReader
        {
            public function __construct(private NotificationEventOccurrence $occurrence) {}

            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                return $this->occurrence;
            }
        };
        $runtime = new NotificationPolicyRuntimeSelection(CanonicalIdentifier::generate(), $versionId,
            new NotificationPolicyConfiguration($definitionId, 1, 'account.security', ['mode' => 'self'],
                'independent', $capability->code, ['mode' => 'unconditional'],
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'immediate'),
            $definition, 1, 1, 1);
        $policies = new class($runtime) implements NotificationPolicyEffectiveVersionReader
        {
            public function __construct(private NotificationPolicyRuntimeSelection $runtime) {}

            public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
            {
                return $this->runtime;
            }

            public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
            {
                if ($this->runtime->versionId->value !== $version->value) {
                    throw new InvalidArgumentException('Effective test policy version is unavailable.');
                }

                return $this->runtime;
            }

            public function activeForEvent(CanonicalIdentifier $eventDefinition, int $eventDefinitionRevision,
                string $purpose): array
            {
                return [$this->runtime];
            }
        };
        $selectors = new NotificationRecipientSelectorRegistry;
        $selectors->registerForCapability($capability, new class($recipient) implements NotificationRecipientSelector
        {
            public function __construct(private CanonicalIdentifier $recipient) {}

            public function family(): string { return 'specific_user'; }

            public function resolve(\App\Application\Communication\NotificationRecipientSelectionRequest $request): array
            {
                return [new NotificationRecipientCandidate(
                    $this->recipient->value, $request->capability->context,
                    $request->context['reference'], 'synthetic-eligibility-evidence',
                )];
            }
        });
        $applicability = new class implements NotificationPolicyApplicabilityResolver
        {
            public function isApplicable(NotificationPolicyRuntimeSelection $policy, NotificationEventOccurrence $occurrence): bool
            {
                return true;
            }
        };

        return new NotificationRecipientSelectionService(
            $occurrences, $selectors, 'notification.worker', $policies, $applicability,
        );
    }
}
