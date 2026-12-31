<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

/** Persists import provenance for review without making reference data effective. */
final class DatabaseReferenceDataImportStore implements ReferenceDataImportStore
{
    private const TABLE = 'platform_reference_data_import_batches';

    public function __construct(private readonly AuthorityChangeGuard $authority) {}

    public function stage(ReferenceDataImportBatch $batch, CanonicalIdentifier $actor, string $reason): string
    {
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Reference-data import reason is unavailable.');
        }
        $identity = ['dataset' => $batch->dataset, 'version' => $batch->version];
        $values = [
            ...$identity,
            'id' => CanonicalIdentifier::generate()->value,
            'source_reference' => $batch->sourceReference,
            'source_digest' => $batch->sourceDigest,
            'batch_digest' => $batch->canonicalDigest(),
            'batch_snapshot' => $batch->canonicalJson(),
            'state' => 'staged',
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'staged_at' => now('UTC'),
        ];

        return DB::transaction(function () use ($identity, $values, $batch, $actor, $reason): string {
            SecurityChangeFence::acquire();
            $this->authority->verify('platform_reference_data.stage_import', $actor, [], [
                'dataset' => $batch->dataset,
                'version' => $batch->version,
                'source_reference' => $batch->sourceReference,
                'source_digest' => $batch->sourceDigest,
                'batch_digest' => $batch->canonicalDigest(),
                'record_count' => count($batch->records),
                'state' => 'staged',
            ], $reason);
            DB::table(self::TABLE)->insertOrIgnore($values);
            $existing = DB::table(self::TABLE)->where($identity)->first();
            if ($existing === null) {
                throw new UnexpectedValueException('Reference-data batch could not be staged.');
            }
            if ($existing->source_reference !== $values['source_reference']
                || $existing->source_digest !== $values['source_digest']
                || $existing->batch_digest !== $values['batch_digest']
                || ! $this->snapshotMatches($existing->batch_snapshot ?? null, $values['batch_snapshot'])) {
                throw new InvalidArgumentException('Reference-data dataset version already has different staged content.');
            }
            if ($existing->state !== 'staged') {
                throw new UnexpectedValueException('Reference-data staging state is unavailable.');
            }

            return $existing->id;
        });
    }

    private function snapshotMatches(mixed $stored, string $expected): bool
    {
        if (! is_string($stored)) {
            return false;
        }
        try {
            $storedValue = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
            $expectedValue = json_decode($expected, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (! is_array($storedValue) || ! is_array($expectedValue)) {
            return false;
        }

        return $this->sortSnapshot($storedValue) === $this->sortSnapshot($expectedValue);
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed>
     */
    private function sortSnapshot(array $value): array
    {
        foreach ($value as $key => $nested) {
            if (is_array($nested)) {
                $value[$key] = $this->sortSnapshot($nested);
            }
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
