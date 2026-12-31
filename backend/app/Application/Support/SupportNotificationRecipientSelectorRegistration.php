<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationRecordRecipientEligibilityReader;
use App\Application\Communication\RecordNotificationRecipientSelector;
use InvalidArgumentException;

/** Registers Support's exact catalogue capabilities against the shared record selector. */
final readonly class SupportNotificationRecipientSelectorRegistration
{
    private RecordNotificationRecipientSelector $selector;

    public function __construct(
        private NotificationRecipientSelectorRegistry $selectors,
        NotificationRecordRecipientEligibilityReader $eligibility,
    ) {
        $this->selector = new RecordNotificationRecipientSelector($eligibility);
    }

    public function register(): void
    {
        foreach (SupportNotificationEventCatalog::definitions() as $definition) {
            $contract = $definition['contract'];
            foreach ($contract->recipientCapabilityInventory as $code => $value) {
                if (($value['selector_family'] ?? null) !== 'record') {
                    throw new InvalidArgumentException('Support recipient capability family is unavailable.');
                }
                $this->selectors->registerForCapability(
                    NotificationRecipientCapabilityContract::fromArray($code, $value),
                    $this->selector,
                );
            }
        }
    }
}
