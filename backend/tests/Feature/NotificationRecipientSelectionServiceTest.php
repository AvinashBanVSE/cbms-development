<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationEventOccurrence;
use App\Application\Communication\NotificationEventOccurrenceReader;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectionService;
use App\Application\Communication\NotificationRecipientSelector;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class NotificationRecipientSelectionServiceTest extends TestCase
{
    public function test_registered_consumer_occurrence_flows_through_the_matching_selector(): void
    {
        $occurrenceId = CanonicalIdentifier::generate();
        $occurrence = $this->occurrence();
        $reader = new class($occurrenceId, $occurrence) implements NotificationEventOccurrenceReader
        {
            public ?string $consumer = null;

            public function __construct(
                private CanonicalIdentifier $expected,
                private NotificationEventOccurrence $occurrence,
            ) {}

            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                if ($this->expected->value !== $occurrence->value) {
                    throw new \InvalidArgumentException('Unexpected occurrence requested.');
                }
                $this->consumer = $consumerReference;

                return $this->occurrence;
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $selector = new class implements NotificationRecipientSelector
        {
            public ?NotificationRecipientSelectionRequest $request = null;

            public function family(): string
            {
                return 'specific_user';
            }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                $this->request = $request;

                return [new NotificationRecipientCandidate(
                    'user:01', 'main', $request->context['reference'], 'owner-membership:01',
                )];
            }
        };
        $registry->register($selector);
        $service = new NotificationRecipientSelectionService($reader, $registry, 'notification.worker');

        $selection = $service->select($occurrenceId, $this->capability());

        self::assertSame('account.owner.recipient', $selection->capability);
        self::assertSame('notification.worker', $reader->consumer);
        self::assertSame('account.owner.recipient', $selector->request?->capability->code);
        self::assertSame('owner:01', $selector->request?->payload['owner_id']);
        self::assertSame($occurrence->occurredAt, $selector->request?->occurredAt);
        self::assertSame(['user:01'], array_map(static fn (NotificationRecipientCandidate $candidate): string =>
            $candidate->reference, $selection->recipients));
    }

    public function test_missing_selector_fails_closed_after_registered_occurrence_read(): void
    {
        $reader = new class($this->occurrence()) implements NotificationEventOccurrenceReader
        {
            public function __construct(private NotificationEventOccurrence $occurrence) {}

            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                return $this->occurrence;
            }
        };
        $service = new NotificationRecipientSelectionService(
            $reader, new NotificationRecipientSelectorRegistry, 'notification.worker',
        );

        $this->expectExceptionMessage('Notification recipient selector is unavailable.');
        $service->select(CanonicalIdentifier::generate(), $this->capability());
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
