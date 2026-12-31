<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact active channel contract selected by a notification policy's catalogue reference. */
final readonly class NotificationPolicyChannelBinding
{
    public function __construct(
        public CanonicalIdentifier $catalogue,
        public string $channel,
        public CanonicalIdentifier $contractVersion,
        public int $contractRevision,
        public int $generation,
    ) {
        if (ProviderChannel::tryFrom($channel) === null || $contractRevision < 1 || $generation < 1) {
            throw new InvalidArgumentException('Notification policy channel binding is unavailable.');
        }
    }
}
