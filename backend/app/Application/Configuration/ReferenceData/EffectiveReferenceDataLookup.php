<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use InvalidArgumentException;

/** Resolves a code only from the currently activated, integrity-checked dataset version. */
final readonly class EffectiveReferenceDataLookup
{
    public function __construct(private ReferenceDataActivationStore $activation) {}

    public function find(string $dataset, string $code): ?ReferenceDataImportRecord
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $dataset) !== 1
            || $code === '' || trim($code) !== $code || ! mb_check_encoding($code, 'UTF-8')
            || mb_strlen($code) > 100
            || preg_match('/[\x00-\x1F\x7F]/', $code) === 1) {
            throw new InvalidArgumentException('Reference-data lookup is unavailable.');
        }

        $active = $this->activation->current($dataset);
        if ($active === null) {
            return null;
        }
        if ($active->batch->dataset !== $dataset) {
            throw new InvalidArgumentException('Effective reference-data evidence is inconsistent.');
        }

        foreach ($active->batch->records as $record) {
            if ($record->code === $code) {
                return $record;
            }
        }

        return null;
    }
}
