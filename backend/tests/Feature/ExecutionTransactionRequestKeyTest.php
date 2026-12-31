<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use InvalidArgumentException;
use Tests\TestCase;

final class ExecutionTransactionRequestKeyTest extends TestCase
{
    public function test_oversized_request_key_is_rejected_before_execution_work(): void
    {
        $called = false;
        $transaction = new ExecutionTransaction(new EventRegistry);

        try {
            $transaction->execute(
                'security',
                'security.session.revoke',
                'context-1',
                str_repeat('k', 151),
                hash('sha256', 'payload'),
                'actor-1',
                function () use (&$called): string {
                    $called = true;

                    return 'committed';
                },
            );
            self::fail('An oversized request key was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid operation envelope.', $exception->getMessage());
        }

        self::assertFalse($called);
    }
}
