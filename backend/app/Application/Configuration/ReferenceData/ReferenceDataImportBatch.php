<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use InvalidArgumentException;
use JsonException;

/**
 * Immutable, provenance-bound import material for shared Indian reference data.
 * No record is persisted or made authoritative by constructing this value.
 *
 * @see Documentation/Normative/Master/CBM_MASTER_BUSINESS_AND_ARCHITECTURE_DECISIONS..md §6B.5
 * @see Documentation/Normative/Master/CBM_MASTER_BUSINESS_AND_ARCHITECTURE_DECISIONS..md §6B.7
 */
final readonly class ReferenceDataImportBatch
{
    /** Bound untrusted staging work before CSV parsing and snapshot construction. */
    public const MAX_SOURCE_BYTES = 2_000_000;

    /** Bound record objects and canonical JSON retained for one staged version. */
    public const MAX_RECORDS = 10_000;

    /** @var list<ReferenceDataImportRecord> */
    public array $records;

    /** @param array<array-key,mixed> $records */
    private function __construct(
        public string $dataset,
        public int $version,
        public string $sourceReference,
        public string $sourceDigest,
        array $records,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $dataset) !== 1 || $version < 1
            || $sourceReference === '' || trim($sourceReference) !== $sourceReference
            || mb_strlen($sourceReference) > 250 || preg_match('/[\x00-\x1F\x7F]/', $sourceReference) === 1
            || preg_match('/^[a-f0-9]{64}$/D', $sourceDigest) !== 1
            || ! array_is_list($records) || $records === [] || count($records) > self::MAX_RECORDS) {
            throw new InvalidArgumentException('Reference-data import batch is unavailable.');
        }

        $codes = [];
        /** @var list<ReferenceDataImportRecord> $validatedRecords */
        $validatedRecords = [];
        foreach ($records as $record) {
            if (! $record instanceof ReferenceDataImportRecord || $record->dataset !== $dataset
                || isset($codes[$record->code])) {
                throw new InvalidArgumentException('Reference-data import batch is unavailable.');
            }
            $codes[$record->code] = true;
            $validatedRecords[] = $record;
        }
        foreach ($validatedRecords as $record) {
            if ($record->parentCode !== null && ! isset($codes[$record->parentCode])) {
                throw new InvalidArgumentException('Reference-data import parent is unavailable.');
            }
        }
        $this->assertNoParentCycle($validatedRecords);
        $this->records = $validatedRecords;
    }

    /** Create a provenance-bound batch only from the exact untrusted source bytes being parsed. */
    public static function fromCsv(
        string $dataset,
        int $version,
        string $sourceReference,
        string $contents,
    ): self {
        if ($contents === '' || strlen($contents) > self::MAX_SOURCE_BYTES || ! mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException('Reference-data CSV source is unavailable.');
        }
        self::assertWellFormedCsv($contents);
        $stream = fopen('php://temp', 'r+');
        if ($stream === false || fwrite($stream, $contents) !== strlen($contents)) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new InvalidArgumentException('Reference-data CSV source is unavailable.');
        }
        rewind($stream);
        $header = fgetcsv($stream, PHP_INT_MAX, ',', '"', '');
        if ($header === false) {
            fclose($stream);
            throw new InvalidArgumentException('Reference-data CSV header is unavailable.');
        }
        if (isset($header[0]) && is_string($header[0])) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        }
        if (! in_array($header, [['code', 'label'], ['code', 'label', 'parent_code']], true)) {
            fclose($stream);
            throw new InvalidArgumentException('Reference-data CSV header is unavailable.');
        }

        $rows = [];
        while (($values = fgetcsv($stream, PHP_INT_MAX, ',', '"', '')) !== false) {
            if ($values === [null]) {
                continue;
            }
            if (count($values) !== count($header)) {
                fclose($stream);
                throw new InvalidArgumentException('Reference-data CSV row is unavailable.');
            }
            $row = array_combine($header, $values);
            if (! is_array($row)
                || ! is_string($row['code'] ?? null)
                || ! is_string($row['label'] ?? null)
                || (array_key_exists('parent_code', $row)
                    && $row['parent_code'] !== null && ! is_string($row['parent_code']))) {
                fclose($stream);
                throw new InvalidArgumentException('Reference-data CSV row is unavailable.');
            }
            if (array_key_exists('parent_code', $row) && $row['parent_code'] === '') {
                $row['parent_code'] = null;
            }
            $rows[] = $row;
            if (count($rows) > self::MAX_RECORDS) {
                fclose($stream);
                throw new InvalidArgumentException('Reference-data import record limit exceeded.');
            }
        }
        fclose($stream);

        if ($rows === []) {
            throw new InvalidArgumentException('Reference-data import rows are unavailable.');
        }
        $records = [];
        foreach ($rows as $row) {
            $parentCode = $row['parent_code'] ?? null;
            $records[] = new ReferenceDataImportRecord(
                $dataset,
                $row['code'],
                $row['label'],
                $parentCode,
            );
        }

        return new self($dataset, $version, $sourceReference, hash('sha256', $contents), $records);
    }

    /** Reconstitute a stored canonical snapshot and validate its complete shape. */
    public static function fromCanonicalJson(string $snapshot): self
    {
        try {
            $value = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Reference-data snapshot is unavailable.', previous: $exception);
        }
        if (! is_array($value) || array_is_list($value)
            || array_diff(array_keys($value), ['dataset', 'version', 'source_reference', 'source_digest', 'records']) !== []
            || array_diff(['dataset', 'version', 'source_reference', 'source_digest', 'records'], array_keys($value)) !== []
            || ! is_string($value['dataset'] ?? null) || ! is_int($value['version'] ?? null)
            || ! is_string($value['source_reference'] ?? null) || ! is_string($value['source_digest'] ?? null)
            || ! is_array($value['records'] ?? null) || ! array_is_list($value['records'])
            || count($value['records']) > self::MAX_RECORDS) {
            throw new InvalidArgumentException('Reference-data snapshot is unavailable.');
        }

        $records = [];
        foreach ($value['records'] as $record) {
            if (! is_array($record) || array_is_list($record)
                || array_diff(array_keys($record), ['dataset', 'code', 'label', 'parent_code']) !== []
                || array_diff(['dataset', 'code', 'label', 'parent_code'], array_keys($record)) !== []
                || ! is_string($record['dataset'] ?? null) || ! is_string($record['code'] ?? null)
                || ! is_string($record['label'] ?? null) || ! array_key_exists('parent_code', $record)
                || ($record['parent_code'] !== null && ! is_string($record['parent_code']))) {
                throw new InvalidArgumentException('Reference-data snapshot is unavailable.');
            }
            $records[] = new ReferenceDataImportRecord(
                $record['dataset'], $record['code'], $record['label'], $record['parent_code'],
            );
        }

        return new self($value['dataset'], $value['version'], $value['source_reference'], $value['source_digest'], $records);
    }

    private static function assertWellFormedCsv(string $contents): void
    {
        $state = 'field_start';
        $length = strlen($contents);
        for ($index = 0; $index < $length; $index++) {
            $character = $contents[$index];
            if ($state === 'quoted') {
                if ($character === '"') {
                    if (($contents[$index + 1] ?? null) === '"') {
                        $index++;
                    } else {
                        $state = 'after_quote';
                    }
                }

                continue;
            }
            if ($state === 'after_quote') {
                if ($character === ',') {
                    $state = 'field_start';
                } elseif ($character === "\r" || $character === "\n") {
                    $state = 'field_start';
                    if ($character === "\r" && ($contents[$index + 1] ?? null) === "\n") {
                        $index++;
                    }
                } else {
                    throw new InvalidArgumentException('Reference-data CSV quoting is unavailable.');
                }

                continue;
            }
            if ($state === 'field_start') {
                if ($character === '"') {
                    $state = 'quoted';
                } elseif ($character === ',') {
                    continue;
                } elseif ($character === "\r" || $character === "\n") {
                    if ($character === "\r" && ($contents[$index + 1] ?? null) === "\n") {
                        $index++;
                    }
                } else {
                    $state = 'unquoted';
                }

                continue;
            }
            if ($character === '"') {
                throw new InvalidArgumentException('Reference-data CSV quoting is unavailable.');
            }
            if ($character === ',') {
                $state = 'field_start';
            } elseif ($character === "\r" || $character === "\n") {
                $state = 'field_start';
                if ($character === "\r" && ($contents[$index + 1] ?? null) === "\n") {
                    $index++;
                }
            }
        }
        if ($state === 'quoted') {
            throw new InvalidArgumentException('Reference-data CSV quoting is unavailable.');
        }
    }

    /** @return list<array{dataset:string,code:string,label:string,parent_code:?string}> */
    public function recordsAsArray(): array
    {
        return array_map(static fn (ReferenceDataImportRecord $record): array => $record->toArray(), $this->records);
    }

    /** @return array{dataset:string,version:int,source_reference:string,source_digest:string,records:list<array{dataset:string,code:string,label:string,parent_code:?string}>} */
    public function toArray(): array
    {
        return [
            'dataset' => $this->dataset,
            'version' => $this->version,
            'source_reference' => $this->sourceReference,
            'source_digest' => $this->sourceDigest,
            'records' => $this->recordsAsArray(),
        ];
    }

    public function canonicalJson(): string
    {
        $records = $this->recordsAsArray();
        usort($records, static fn (array $left, array $right): int => $left['code'] <=> $right['code']);
        try {
            return json_encode([
                'dataset' => $this->dataset,
                'version' => $this->version,
                'source_reference' => $this->sourceReference,
                'source_digest' => $this->sourceDigest,
                'records' => $records,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Reference-data import batch is unavailable.', previous: $exception);
        }
    }

    public function canonicalDigest(): string
    {
        return hash('sha256', $this->canonicalJson());
    }

    /** @param list<ReferenceDataImportRecord> $records */
    private function assertNoParentCycle(array $records): void
    {
        /** @var array<string,?string> $parents */
        $parents = [];
        foreach ($records as $record) {
            $parents[$record->code] = $record->parentCode;
        }
        /** @var array<string,true> $completed */
        $completed = [];
        /** @var array<string,true> $active */
        $active = [];
        foreach ($parents as $code => $_parent) {
            if (isset($completed[$code])) {
                continue;
            }

            /** @var list<string> $path */
            $path = [];
            $current = $code;
            while ($current !== null && array_key_exists($current, $parents)
                && ! isset($completed[$current])) {
                if (isset($active[$current])) {
                    throw new InvalidArgumentException('Reference-data import contains a parent cycle.');
                }
                $active[$current] = true;
                $path[] = $current;
                $current = $parents[$current];
            }

            foreach ($path as $visitedCode) {
                unset($active[$visitedCode]);
                $completed[$visitedCode] = true;
            }
        }
    }
}
