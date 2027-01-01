<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Testing\PendingCommand;
use Symfony\Component\Console\Command\Command;
use Tests\TestCase;

final class PendingBusinessMappingExpiryCommandTest extends TestCase
{
    public function test_expiry_command_is_registered_and_rejects_an_unbounded_batch_before_database_access(): void
    {
        $pending = $this->artisan('business-mappings:expire', ['--batch' => '251']);
        self::assertInstanceOf(PendingCommand::class, $pending);
        $pending
            ->expectsOutput('The mapping expiry batch must be an integer from 1 through 250.')
            ->assertExitCode(Command::FAILURE);
    }
}
