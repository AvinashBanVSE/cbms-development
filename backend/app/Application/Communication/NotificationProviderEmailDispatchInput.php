<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/**
 * Non-secret generic dispatch envelope produced by the authorized message,
 * recipient and route composition layer.
 *
 * The envelope does not decide who may receive a message or which provider is
 * eligible. It carries the selected account and resolved endpoint so the
 * worker can revalidate the current destination before any provider effect.
 */
final readonly class NotificationProviderEmailDispatchInput
{
    public string $recipientReference;

    public string $recipientEndpointReference;

    public function __construct(
        public ProviderEmailSubmission $submission,
        public NotificationRecipientCandidate $recipientCandidate,
        public NotificationRecipientEndpoint $recipientEndpoint,
        public NotificationRecipientDeliveryEligibilityRequest $deliveryEligibility,
        public string $routeReference,
        public int $routeVersion,
        public string $senderIdentityReference,
    ) {
        $this->recipientReference = $recipientCandidate->reference;
        $this->recipientEndpointReference = $recipientEndpoint->endpointReference;
        foreach ([
            $this->recipientReference,
            $this->recipientEndpointReference,
            $routeReference,
            $senderIdentityReference,
        ] as $reference) {
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Notification provider dispatch reference is unavailable.');
            }
        }
        if ($routeVersion < 1) {
            throw new InvalidArgumentException('Notification provider dispatch route version is unavailable.');
        }
        if ($recipientEndpoint->channel !== ProviderChannel::Email->value
            || $recipientEndpoint->recipientReference !== $recipientCandidate->reference
            || $deliveryEligibility->candidate->reference !== $recipientCandidate->reference
            || $deliveryEligibility->candidate->context !== $recipientCandidate->context
            || $deliveryEligibility->candidate->contextReference !== $recipientCandidate->contextReference
            || $deliveryEligibility->candidate->eligibilityEvidenceReference !== $recipientCandidate->eligibilityEvidenceReference
            || $deliveryEligibility->consentScope->recipientAccountReference !== $recipientCandidate->reference
            || $deliveryEligibility->consentScope->endpointReference !== $recipientEndpoint->endpointReference
            || $deliveryEligibility->consentScope->channel !== ProviderChannel::Email->value
            || $submission->recipientAddress !== $recipientEndpoint->destination) {
            throw new InvalidArgumentException('Notification provider dispatch endpoint is unavailable or mismatched.');
        }
    }
}
