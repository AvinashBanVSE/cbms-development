<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Source-owned purpose classification; runtime policy cannot mark consent as not required. */
final readonly class NotificationConsentPurposeContract
{
    public function __construct(
        public string $purpose,
        public bool $consentRequired,
        public string $contractReference,
        public ?string $independentBasisReference = null,
    ) {
        foreach (array_filter([$purpose, $contractReference, $independentBasisReference], static fn (?string $value): bool => $value !== null) as $reference) {
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Notification consent purpose contract is unavailable.');
            }
        }
        if (! $consentRequired && $independentBasisReference === null) {
            throw new InvalidArgumentException('Notification consent purpose contract is unavailable.');
        }
        if ($consentRequired && $independentBasisReference !== null) {
            throw new InvalidArgumentException('Notification consent purpose contract is ambiguous.');
        }
    }
}
