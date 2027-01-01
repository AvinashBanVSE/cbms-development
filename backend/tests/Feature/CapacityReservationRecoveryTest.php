<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\CapacityReservation;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GF-10D AR-04 recovery regression over the durable reservation ledger. */
final class CapacityReservationRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pending_allocation_replay_after_service_recreation_reuses_the_persisted_reservation(): void
    {
        $pool = 'recovery-pool-'.CanonicalIdentifier::generate()->value;
        $subject = 'organization:'.CanonicalIdentifier::generate()->value;
        $attempt = CanonicalIdentifier::generate();

        DB::table('capacity_pools')->insert([
            'pool_key' => $pool,
            'limit_value' => 1,
            'version' => 1,
        ]);
        DB::table('execution_attempts')->insert([
            'id' => $attempt->value,
            'owner' => 'Recovery',
            'operation' => 'capacity.reserve',
            'context_key' => $subject,
            'request_key' => $attempt->value,
            'fingerprint' => hash('sha256', $attempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);

        $allocation = (new CapacityReservation)->reserve($pool, $subject, $attempt->value, 60, 1);

        // A new service instance models application restart without changing database state.
        $recoveredAllocation = (new CapacityReservation)->reserve($pool, $subject, $attempt->value, 60, 1);

        self::assertSame($allocation, $recoveredAllocation);
        self::assertSame(1, DB::table('capacity_allocations')->where('pool_key', $pool)->count());
        self::assertSame('reserved', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));
        self::assertSame($attempt->value, DB::table('capacity_allocations')->where('id', $allocation)->value('attempt_id'));
    }
}
