<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventOccurrence;
use App\Application\Communication\NotificationEventOccurrenceReader;
use App\Application\Communication\NotificationPolicyEffectiveVersionReader;
use App\Application\Communication\NotificationPolicyRuntimeSelection;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientSelectionConsumerComposition;
use App\Application\Communication\NotificationRecordRecipientEligibilityReader;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationRecipientSelectionConsumerCompositionTest extends TestCase
{
    public function test_catalogue_consumers_are_composed_with_exact_selection_services(): void
    {
        $composition = $this->composition();

        self::assertSame(
            'security.notification',
            $composition->forConsumer('security.notification')->consumerReference(),
        );
        self::assertSame(
            'support.notification',
            $composition->forConsumer('support.notification')->consumerReference(),
        );
    }

    public function test_unregistered_consumer_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->composition()->forConsumer('unregistered.consumer');
    }

    private function composition(): NotificationRecipientSelectionConsumerComposition
    {
        return new NotificationRecipientSelectionConsumerComposition(
            new class implements NotificationEventOccurrenceReader
            {
                public function forRegisteredConsumer(
                    CanonicalIdentifier $occurrence,
                    string $consumerReference,
                ): NotificationEventOccurrence {
                    throw new InvalidArgumentException('No occurrence fixture is configured.');
                }
            },
            new class implements NotificationPolicyEffectiveVersionReader
            {
                public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
                {
                    throw new InvalidArgumentException('No policy fixture is configured.');
                }

                public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
                {
                    throw new InvalidArgumentException('No policy fixture is configured.');
                }

                public function activeForEvent(
                    CanonicalIdentifier $eventDefinition,
                    int $eventDefinitionRevision,
                    string $purpose,
                ): array {
                    throw new InvalidArgumentException('No policy fixture is configured.');
                }
            },
            new class implements NotificationSpecificUserEligibilityReader
            {
                public function eligibleCandidate(
                    string $accountReference,
                    string $context,
                    string $contextReference,
                    string $purpose,
                    string $eventTimeBasis,
                    ?CarbonImmutable $occurredAt,
                ): ?NotificationRecipientCandidate {
                    throw new InvalidArgumentException('No eligibility fixture is configured.');
                }
            },
            new class implements NotificationRecordRecipientEligibilityReader
            {
                /** @return list<\App\Application\Communication\NotificationRecordRecipientEligibilityEvidence> */
                public function eligibleForRecord(
                    string $recordReference,
                    string $context,
                    string $contextReference,
                    string $purpose,
                    string $eventTimeBasis,
                    ?CarbonImmutable $occurredAt,
                ): array {
                    throw new InvalidArgumentException('No eligibility fixture is configured.');
                }
            },
        );
    }
}
