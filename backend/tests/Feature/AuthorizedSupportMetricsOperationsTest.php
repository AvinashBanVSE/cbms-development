<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\AuthorizedSupportMetricsOperations;
use App\Application\Support\SupportMetricsReader;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportMetricsOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_authorized_metrics_bind_scope_and_window_before_aggregation(): void
    {
        $actor = CanonicalIdentifier::generate();
        $outerTransactionLevel = DB::transactionLevel();
        $authority = new class implements AuthorityChangeGuard
        {
            /** @var array<string,mixed>|null */
            public ?array $before = null;

            /** @var array<string,mixed>|null */
            public ?array $after = null;

            public ?string $operation = null;

            public ?string $reason = null;

            public ?int $transactionLevel = null;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->operation = $operation;
                $this->before = $before;
                $this->after = $after;
                $this->reason = $reason;
                $this->transactionLevel = DB::transactionLevel();
            }
        };
        $operations = new AuthorizedSupportMetricsOperations(new SupportMetricsReader, $authority);

        $snapshot = $operations->snapshot(
            'support-scope-authorized-metrics',
            CarbonImmutable::parse('2027-01-01T00:00:00+05:30'),
            CarbonImmutable::parse('2027-01-02T00:00:00+05:30'),
            $actor,
            'read Support metrics for an exact scope',
        );

        self::assertSame('support_metrics.read', $authority->operation);
        self::assertGreaterThan($outerTransactionLevel, $authority->transactionLevel);
        self::assertSame('read Support metrics for an exact scope', $authority->reason);
        self::assertSame([
            'record_family' => 'support',
            'record_type' => 'support_metrics',
            'scope_reference' => 'support-scope-authorized-metrics',
        ], $authority->before);
        self::assertSame('2026-12-31T18:30:00+00:00', $authority->after['window_from']);
        self::assertSame('2027-01-01T18:30:00+00:00', $authority->after['window_to']);
        self::assertSame('UTC', $authority->after['timezone']);
        self::assertSame('support-scope-authorized-metrics', $snapshot['scope_reference']);
    }

    public function test_denied_metrics_authority_prevents_aggregate_reads(): void
    {
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            if (preg_match('/support_(tickets|ticket_history|ticket_sla_measurements|escalations|ticket_feedback)/', $query->sql) === 1) {
                $queries[] = $query->sql;
            }
        });
        $operations = new AuthorizedSupportMetricsOperations(
            new SupportMetricsReader,
            new class implements AuthorityChangeGuard
            {
                public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
                {
                    SecurityChangeFence::assertHeld();
                    throw new InvalidArgumentException('Support metrics access denied.');
                }
            },
        );

        try {
            $operations->snapshot(
                'support-scope-denied-metrics', CarbonImmutable::parse('2027-01-01T00:00:00Z'),
                CarbonImmutable::parse('2027-01-02T00:00:00Z'), CanonicalIdentifier::generate(),
                'reject unauthorized metrics read',
            );
            self::fail('Denied metrics access must not return an aggregate.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support metrics access denied.', $exception->getMessage());
        }

        self::assertSame([], $queries);
    }
}
