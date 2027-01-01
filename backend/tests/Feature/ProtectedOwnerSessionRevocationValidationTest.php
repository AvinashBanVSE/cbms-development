<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\DomainTransactionBoundary;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Execution\OperationRegistry;
use App\Application\Installation\ProtectedConsoleAuthority;
use App\Application\Installation\ProtectedConsolePurpose;
use App\Application\Installation\ProtectedInstallationBoundary;
use App\Application\Installation\ProtectedOwnerSessionRevocation;
use App\Application\Installation\ProtectedOwnerSessionRevocationEffects;
use App\Application\Security\SessionAdministrationEventCapture;
use App\Shared\Configuration\TypedConfiguration;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class ProtectedOwnerSessionRevocationValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_request_key_and_reason_reject_malformed_utf8_and_control_bytes_before_audit(): void
    {
        $events = new EventRegistry;
        $execution = new ExecutionTransaction($events);
        $console = new class implements ProtectedConsoleAuthority
        {
            public function assertAuthorized(CanonicalIdentifier $target, ProtectedConsolePurpose $purpose): void {}
        };
        $effects = new class implements ProtectedOwnerSessionRevocationEffects
        {
            public function confirm(CanonicalIdentifier $target, CanonicalIdentifier $account, string $reason): string
            {
                throw new \LogicException('Invalid request data must be rejected before console confirmation.');
            }
        };
        $revocation = new ProtectedOwnerSessionRevocation(
            new ProtectedInstallationBoundary(new DomainTransactionBoundary($execution), $console),
            $execution,
            new OperationRegistry(new TypedConfiguration),
            new SessionAdministrationEventCapture($execution, $events),
            $effects,
        );
        $auditBefore = DB::table('mandatory_audit')->count();
        $outboxBefore = DB::table('durable_outbox')->count();
        $target = CanonicalIdentifier::generate();

        foreach ([
            ["\nleading-key", 'Valid emergency reason'],
            ["trailing-key\t", 'Valid emergency reason'],
            ["invalid-\xff-key", 'Valid emergency reason'],
            ['valid-key', "\nleading reason"],
            ['valid-key', "trailing reason\t"],
            ['valid-key', "invalid-\xff-reason"],
        ] as [$requestKey, $reason]) {
            try {
                $revocation->revoke($target, $requestKey, $reason);
                self::fail('Unsafe protected revocation evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Protected session revocation unavailable.', $exception->getMessage());
            }
        }

        self::assertSame($auditBefore, DB::table('mandatory_audit')->count());
        self::assertSame($outboxBefore, DB::table('durable_outbox')->count());
    }
}
