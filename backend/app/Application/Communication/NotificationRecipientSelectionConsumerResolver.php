<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Resolves development-registered recipient selection services by their exact event consumer identity. */
interface NotificationRecipientSelectionConsumerResolver
{
    public function forConsumer(string $consumerReference): NotificationRecipientSelectionService;
}
