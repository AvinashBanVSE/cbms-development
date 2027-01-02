<?php

declare(strict_types=1);

namespace App\Application\Security;

use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Application\Communication\SpecificUserNotificationRecipientSelector;
use InvalidArgumentException;

/** Registers Security's fixed account-owner capabilities against the shared specific-user selector. */
final readonly class SecurityNotificationRecipientSelectorRegistration
{
    private SpecificUserNotificationRecipientSelector $selector;

    public function __construct(
        private NotificationRecipientSelectorRegistry $selectors,
        NotificationSpecificUserEligibilityReader $eligibility,
    ) {
        $this->selector = new SpecificUserNotificationRecipientSelector($eligibility, 'account');
    }

    public function register(): void
    {
        foreach (SecurityNotificationEventCatalog::definitions() as $definition) {
            $contract = $definition['contract'];
            foreach ($contract->recipientCapabilityInventory as $code => $value) {
                if (! self::isSupportedCapability($value)) {
                    throw new InvalidArgumentException('Security recipient capability is unavailable.');
                }
                $this->selectors->registerForCapability(
                    NotificationRecipientCapabilityContract::fromArray($code, $value),
                    $this->selector,
                );
            }
        }
    }

    private static function isSupportedCapability(mixed $value): bool
    {
        return is_array($value) && ($value['selector_family'] ?? null) === 'specific_user'
            && in_array($value['context'] ?? null, ['security.session', 'security.account'], true);
    }
}
