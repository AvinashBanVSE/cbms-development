<?php

declare(strict_types=1);

namespace App\Application\Execution;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** AR-04 allocation ledger; each operation runs under the exact pool row lock. */
final class CapacityReservation
{
    public function reserve(
        string $pool,
        string $subject,
        string $attempt,
        int $seconds,
        ?int $effectiveLimit = null,
        bool $subjectScoped = false,
    ): string {
        if ($pool === '' || $subject === '' || $seconds < 1) {
            throw new InvalidArgumentException('Invalid allocation request.');
        }

        return DB::transaction(function () use ($pool, $subject, $attempt, $seconds, $effectiveLimit, $subjectScoped): string {
            $this->lockPending($attempt);
            $record = DB::table('capacity_pools')->where('pool_key', $pool)->lockForUpdate()->first();
            if ($record === null) {
                throw new InvalidArgumentException('Unknown capacity pool.');
            }
            // Expiry alone is not proof of noncommit. Reclaim only a hold
            // whose operation is authoritatively aborted; uncertain and
            // pending attempts remain fenced even after their deadline.
            DB::table('capacity_allocations')->where('pool_key', $pool)->where('state', 'reserved')
                ->whereRaw('expires_at <= clock_timestamp()')
                ->whereExists(static fn (Builder $query) => $query->selectRaw('1')->from('execution_attempts')
                    ->whereColumn('execution_attempts.id', 'capacity_allocations.attempt_id')
                    ->where('execution_attempts.status', 'aborted'))
                ->update(['state' => 'released']);
            $existingAllocations = DB::table('capacity_allocations')->where('pool_key', $pool)
                ->where('subject_key', $subject)->whereIn('state', ['reserved', 'consumed', 'uncertain']);
            if ($subjectScoped) {
                $existingAllocations->where('attempt_id', $attempt);
            }
            $existing = $existingAllocations->first();
            if ($existing !== null) {
                if ($existing->attempt_id === $attempt && $existing->state === 'reserved' && is_string($existing->id)) {
                    return $existing->id;
                }
                throw new InvalidArgumentException('Allocation conflict.');
            }
            $allocations = DB::table('capacity_allocations')->where('pool_key', $pool)
                ->whereIn('state', ['reserved', 'consumed', 'uncertain']);
            // A commercial effective limit is scoped to its exact subject, and
            // each attempt reserves one unit. Callers without a commercial
            // limit retain pool-wide, single-allocation-per-subject behavior.
            if ($subjectScoped) {
                $allocations->where('subject_key', $subject);
            }
            $used = $allocations->count();
            $limit = $subjectScoped ? $effectiveLimit : $record->limit_value;
            if ($limit !== null && $used >= $limit) {
                throw new InvalidArgumentException('Capacity unavailable.');
            }
            $id = CanonicalIdentifier::generate()->value;
            DB::table('capacity_allocations')->insert([
                'id' => $id, 'pool_key' => $pool, 'subject_key' => $subject, 'attempt_id' => $attempt,
                'state' => 'reserved', 'expires_at' => now()->addSeconds($seconds), 'created_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    public function convert(string $pool, string $allocation, string $attempt): void
    {
        DB::transaction(function () use ($pool, $allocation, $attempt): void {
            $this->lockPending($attempt);
            if (DB::table('capacity_pools')->where('pool_key', $pool)->lockForUpdate()->first() === null) {
                throw new InvalidArgumentException('Unknown capacity pool.');
            }
            $row = DB::table('capacity_allocations')->where('id', $allocation)->where('pool_key', $pool)->lockForUpdate()->first();
            if ($row === null || $row->attempt_id !== $attempt || ! in_array($row->state, ['reserved', 'consumed'], true)) {
                throw new InvalidArgumentException('Invalid allocation transition.');
            }
            if ($row->state === 'reserved') {
                $changed = DB::table('capacity_allocations')->where('id', $allocation)
                    ->whereRaw('expires_at > clock_timestamp()')->update(['state' => 'consumed']);
                if ($changed !== 1) {
                    throw new InvalidArgumentException('Expired allocation cannot be converted.');
                }
            }
        }, 3);
    }

    /** Serialize status transitions before waiting on the pool or its allocations. */
    private function lockPending(string $attempt): void
    {
        if (DB::table('execution_attempts')->where('id', $attempt)->where('status', 'pending')
            ->lockForUpdate()->first(['id']) === null) {
            throw new InvalidArgumentException('Allocation requires a pending operation.');
        }
    }
}
