<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Immutable source-defined consent-purpose inventory; runtime notification policy cannot extend it. */
final readonly class NotificationConsentPurposeRegistry
{
    /** @var array<string,NotificationConsentPurposeContract> */
    private array $contracts;

    /** @param list<NotificationConsentPurposeContract> $contracts */
    public function __construct(array $contracts)
    {
        if (! array_is_list($contracts)) {
            throw new InvalidArgumentException('Notification consent purpose inventory is unavailable.');
        }
        $registered = [];
        foreach ($contracts as $contract) {
            if (! $contract instanceof NotificationConsentPurposeContract
                || isset($registered[$contract->purpose])) {
                throw new InvalidArgumentException('Notification consent purpose inventory is unavailable.');
            }
            $registered[$contract->purpose] = $contract;
        }
        $this->contracts = $registered;
    }

    public static function builtIn(): self
    {
        return new self([RecoveryNoticePurposeContract::consentPurposeContract()]);
    }

    public function require(string $purpose): NotificationConsentPurposeContract
    {
        return $this->contracts[$purpose]
            ?? throw new InvalidArgumentException('Notification consent purpose is unavailable.');
    }
}
