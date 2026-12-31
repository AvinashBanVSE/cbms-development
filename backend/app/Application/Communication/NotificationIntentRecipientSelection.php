<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Candidate identities resolved for one exact, currently claimed notification intent. */
final readonly class NotificationIntentRecipientSelection
{
    public string $consumerReference;

    public function __construct(
        public CanonicalIdentifier $intent,
        public CanonicalIdentifier $occurrence,
        public CanonicalIdentifier $policyVersion,
        public string $purpose,
        public NotificationRecipientSelection $recipients,
        public NotificationPolicyChannelBinding $channel,
    ) {
        if ($recipients->consumerReference === null) {
            throw new InvalidArgumentException('Notification intent selection consumer is unavailable.');
        }
        $this->consumerReference = $recipients->consumerReference;
    }
}
