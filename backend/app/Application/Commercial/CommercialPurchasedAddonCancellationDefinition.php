<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Idempotency and source revision for one end-of-term Add-on cancellation request. */
final readonly class CommercialPurchasedAddonCancellationDefinition
{
    public function __construct(
        public CanonicalIdentifier $currentAddon,
        public int $sourceRevision,
        public string $idempotencyKey,
    ) {
        if ($sourceRevision < 1 || $idempotencyKey === '' || trim($idempotencyKey) !== $idempotencyKey
            || mb_strlen($idempotencyKey) > 150 || preg_match('/[\r\n\x00]/', $idempotencyKey) === 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Purchased add-on cancellation request is unavailable.');
        }
    }
}
