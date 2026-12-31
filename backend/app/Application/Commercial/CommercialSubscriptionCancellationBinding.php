<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Binds cancellation to one pending, accepted end-of-term Order. */
final readonly class CommercialSubscriptionCancellationBinding
{
    public function __construct(
        public CanonicalIdentifier $order,
        public int $expectedOrderRevision,
        public string $acceptedOrderTermsFingerprint,
    ) {
        if ($expectedOrderRevision < 1
            || preg_match('/^[a-f0-9]{64}$/D', $acceptedOrderTermsFingerprint) !== 1) {
            throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'order_id' => $this->order->value,
            'order_revision' => $this->expectedOrderRevision,
            'accepted_order_terms_fingerprint' => $this->acceptedOrderTermsFingerprint,
        ];
    }
}
