<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\ExecutionOutcome;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ExecutionOutcomeContractTest extends TestCase
{
    #[Test]
    public function committed_outcomes_fit_the_durable_column_and_are_single_line(): void
    {
        ExecutionOutcome::assertKey('revision:'.str_repeat('a', 141));

        foreach ([
            '',
            ' leading-space',
            'trailing-space ',
            "line\nbreak",
            str_repeat('x', 151),
        ] as $invalid) {
            try {
                ExecutionOutcome::assertKey($invalid);
                self::fail('Invalid durable outcome key was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid committed outcome.', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function typed_execution_outcomes_validate_the_key_at_construction(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ExecutionOutcome(str_repeat('x', 151), []);
    }
}
