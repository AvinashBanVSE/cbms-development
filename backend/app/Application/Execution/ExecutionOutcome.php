<?php

declare(strict_types=1);

namespace App\Application\Execution;

use InvalidArgumentException;

/** Outcome and nonsecret owning evidence committed by the execution envelope. */
final readonly class ExecutionOutcome
{
    /** @param array<string, mixed> $auditFacts */
    public function __construct(public string $key, public array $auditFacts)
    {
        self::assertKey($key);
    }

    /** Keep application outcomes inside the durable outcome_key contract. */
    public static function assertKey(string $key): void
    {
        if ($key === '' || trim($key) !== $key || strlen($key) > 150
            || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            throw new InvalidArgumentException('Invalid committed outcome.');
        }
    }
}
