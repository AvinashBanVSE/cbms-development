<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationRecipientSelectionConsumerResolver;
use App\Application\Communication\NotificationRecipientSelectionService;
use App\Application\Security\SecurityNotificationEventCatalog;
use App\Application\Support\SupportNotificationEventCatalog;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DatabaseNotificationRecipientSelectionConsumerResolverTest extends TestCase
{
    public function test_production_composition_registers_each_catalogued_consumer(): void
    {
        $resolver = new DatabaseNotificationRecipientSelectionConsumerResolver;
        $references = [];
        foreach ([SecurityNotificationEventCatalog::definitions(), SupportNotificationEventCatalog::definitions()] as $definitions) {
            foreach ($definitions as $definition) {
                foreach ($definition['contract']->consumers as $reference) {
                    $references[$reference] = true;
                }
            }
        }

        self::assertNotEmpty($references);
        foreach (array_keys($references) as $reference) {
            self::assertInstanceOf(NotificationRecipientSelectionService::class, $resolver->forConsumer($reference));
        }
    }

    public function test_production_composition_rejects_an_unregistered_consumer(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Notification selection consumer is unavailable.');

        (new DatabaseNotificationRecipientSelectionConsumerResolver)->forConsumer('unknown.consumer');
    }
}
