<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** One policy-bound recipient selection; separate policies remain separately addressable. */
final readonly class NotificationPolicyRecipientSelection
{
    public function __construct(
        public NotificationPolicyRuntimeSelection $policy,
        public NotificationRecipientSelection $recipients,
    ) {}
}
