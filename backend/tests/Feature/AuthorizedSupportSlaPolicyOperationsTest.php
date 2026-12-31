<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\AuthorizedSupportSlaPolicyOperations;
use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaPolicyVersionLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportSlaPolicyOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_policy_authority_and_immutable_write_share_a_transaction(): void
    {
        $outerLevel = DB::transactionLevel();
        $guard = new class implements AuthorityChangeGuard
        {
            public ?int $transactionLevel = null;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                if ($operation !== 'support_sla_policy_versions.define'
                    || ($after['record_type'] ?? null) !== 'support_sla_policy_version'
                    || ($after['policy_reference'] ?? null) !== 'support-sla-policy-test') {
                    throw new InvalidArgumentException('Support SLA policy authority binding unavailable.');
                }
                $this->transactionLevel = DB::transactionLevel();
            }
        };
        $operations = new AuthorizedSupportSlaPolicyOperations(new SupportSlaPolicyVersionLedger, $guard);
        $id = CanonicalIdentifier::generate();

        $result = $operations->define(
            $id, 'support-sla-policy-test', 'v1', SupportSlaCycleType::Resolution, 3600,
            null, false, CarbonImmutable::parse('2027-01-01T00:00:00Z'), null,
            CanonicalIdentifier::generate(), 'define synthetic SLA policy',
        );

        self::assertSame($id->value, $result->value);
        self::assertGreaterThan($outerLevel, $guard->transactionLevel);
        self::assertSame(1, DB::table('support_sla_policy_versions')->where('id', $id->value)->count());
    }

    public function test_denied_policy_authority_does_not_write_a_version(): void
    {
        $id = CanonicalIdentifier::generate();
        $operations = new AuthorizedSupportSlaPolicyOperations(
            new SupportSlaPolicyVersionLedger,
            new class implements AuthorityChangeGuard
            {
                public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                    array $after, string $reason): void
                {
                    SecurityChangeFence::assertHeld();
                    throw new InvalidArgumentException('Support SLA policy access denied.');
                }
            },
        );

        try {
            $operations->define(
                $id, 'support-sla-policy-denied', 'v1', SupportSlaCycleType::Resolution, 3600,
                null, false, CarbonImmutable::parse('2027-01-01T00:00:00Z'), null,
                CanonicalIdentifier::generate(), 'reject unauthorized synthetic SLA policy',
            );
            self::fail('Denied policy authority must not persist a version.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support SLA policy access denied.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('support_sla_policy_versions')->where('id', $id->value)->count());
    }
}
