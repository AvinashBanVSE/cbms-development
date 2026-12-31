<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use UnexpectedValueException;

/** Persists import provenance for review without making reference data effective. */
final class DatabaseReferenceDataImportStore implements ReferenceDataImportStore
{
    private const TABLE = 'platform_reference_data_import_batches';

    public function stage(ReferenceDataImportBatch $batch): string
    {
        $identity = ['dataset' => $batch->dataset, 'version' => $batch->version];
        $values = [
            ...$identity,
            'id' => (string) Str::uuid(),
            'source_reference' => $batch->sourceReference,
            'source_digest' => $batch->sourceDigest,
            'batch_digest' => $batch->canonicalDigest(),
            'batch_snapshot' => $batch->canonicalJson(),
            'state' => 'staged',
            'staged_at' => now('UTC'),
        ];

        return DB::transaction(function () use ($identity, $values): string {
            DB::table(self::TABLE)->insertOrIgnore($values);
            $existing = DB::table(self::TABLE)->where($identity)->first();
            if ($existing === null) {
                throw new UnexpectedValueException('Reference-data batch could not be staged.');
            }
            if ($existing->source_reference !== $values['source_reference']
                || $existing->source_digest !== $values['source_digest']
                || $existing->batch_digest !== $values['batch_digest']) {
                throw new InvalidArgumentException('Reference-data dataset version already has different staged content.');
            }
            if ($existing->state !== 'staged') {
                throw new UnexpectedValueException('Reference-data staging state is unavailable.');
            }

            return $existing->id;
        });
    }
}
