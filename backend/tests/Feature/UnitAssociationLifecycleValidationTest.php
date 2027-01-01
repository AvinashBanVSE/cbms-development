<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\AccountIdentity\UnitAssociationLifecycle;
use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Execution\TrustedContext;
use App\Domain\AccountIdentity\AssociationAction;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class UnitAssociationLifecycleValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_audit_reason_rejects_invalid_utf8_and_control_bytes_before_state_changes(): void
    {
        $actorId = CanonicalIdentifier::generate();
        $contextId = CanonicalIdentifier::generate();
        $accountId = CanonicalIdentifier::generate();
        $unitId = CanonicalIdentifier::generate();
        $sessionId = CanonicalIdentifier::generate();
        $actor = TrustedContext::fromVerifiedFacts($actorId, $actorId, 'customer', $contextId, 'operate');
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
            {
                $this->calls++;
            }
        };
        $lifecycle = new UnitAssociationLifecycle(app(CentralAuthorization::class), $guard);
        $associationsBefore = DB::table('user_business_associations')->count();
        $historyBefore = DB::table('user_business_association_history')->count();

        foreach (["\nleading line break", "trailing tab\t", "nul\0byte", "delete\x7fbyte", "invalid-\xff-utf8"] as $reason) {
            try {
                $lifecycle->change($actor, $sessionId, 'isolated-secret', $accountId, $unitId,
                    AssociationAction::Establish, 0, $reason);
                self::fail('Unsafe association audit evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Association change unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, $guard->calls);
        self::assertSame($associationsBefore, DB::table('user_business_associations')->count());
        self::assertSame($historyBefore, DB::table('user_business_association_history')->count());
    }
}
