<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Security\SecurityNotificationEventCatalog;
use App\Application\Security\SecurityNotificationRecipientSelectorRegistration;
use App\Application\Support\SupportNotificationEventCatalog;
use App\Application\Support\SupportNotificationRecipientSelectorRegistration;
use InvalidArgumentException;

/**
 * Builds delivery-time selection services from the exact consumers and selector
 * implementations declared by the current Security and Support event catalogues.
 * Container binding remains an integration concern of the application owner.
 */
final readonly class NotificationRecipientSelectionConsumerComposition implements
    NotificationRecipientSelectionConsumerResolver
{
    private RegisteredNotificationRecipientSelectionConsumers $consumers;

    public function __construct(
        NotificationEventOccurrenceReader $occurrences,
        NotificationPolicyEffectiveVersionReader $policies,
        NotificationSpecificUserEligibilityReader $securityEligibility,
        NotificationRecordRecipientEligibilityReader $supportEligibility,
        ?NotificationPolicyApplicabilityResolver $applicability = null,
    ) {
        $selectors = new NotificationRecipientSelectorRegistry;
        (new SecurityNotificationRecipientSelectorRegistration($selectors, $securityEligibility))->register();
        (new SupportNotificationRecipientSelectorRegistration($selectors, $supportEligibility))->register();

        $references = [];
        $catalogues = [
            SecurityNotificationEventCatalog::definitions(),
            SupportNotificationEventCatalog::definitions(),
        ];
        foreach ($catalogues as $definitions) {
            foreach ($definitions as $definition) {
                foreach ($definition['contract']->consumers as $reference) {
                    $references[$reference] = true;
                }
            }
        }
        if ($references === []) {
            throw new InvalidArgumentException('Notification event consumer catalogue is unavailable.');
        }

        $policyApplicability = $applicability ?? new EvidenceBackedNotificationPolicyApplicabilityResolver;
        $services = [];
        foreach (array_keys($references) as $reference) {
            $services[$reference] = new NotificationRecipientSelectionService(
                $occurrences,
                $selectors,
                $reference,
                $policies,
                $policyApplicability,
            );
        }
        $this->consumers = new RegisteredNotificationRecipientSelectionConsumers($services);
    }

    public function forConsumer(string $consumerReference): NotificationRecipientSelectionService
    {
        return $this->consumers->forConsumer($consumerReference);
    }
}
