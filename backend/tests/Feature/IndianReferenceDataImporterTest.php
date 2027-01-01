<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Configuration\ReferenceData\IndianReferenceDataImporter;
use App\Application\Configuration\ReferenceData\ReferenceDataImportBatch;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class IndianReferenceDataImporterTest extends TestCase
{
    public function test_import_preserves_string_codes_and_produces_a_stable_provenance_bound_batch(): void
    {
        $csv = "code,label,parent_code\n001,First District,S1\n010,Second District,S1\nS1,Example State,\n";
        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.district', 4, 'owner-approved-india-districts-2027', $csv,
        );

        self::assertSame('001', $batch->records[0]->code);
        self::assertSame('india.district', $batch->records[0]->dataset);
        self::assertSame(hash('sha256', $csv), $batch->sourceDigest);
        self::assertSame($batch->canonicalDigest(), hash('sha256', $batch->canonicalJson()));
        self::assertSame($batch->toArray(), $batch->toArray());
    }

    public function test_csv_import_parses_synthetic_rows_and_derives_digest_from_source_bytes(): void
    {
        $csv = "code,label,parent_code\r\n001,Fixture District,S1\r\nS1,Fixture State,\r\n";
        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.district', 4, 'synthetic-test-source', $csv,
        );

        self::assertSame(hash('sha256', $csv), $batch->sourceDigest);
        self::assertSame('001', $batch->records[0]->code);
        self::assertSame('Fixture District', $batch->records[0]->label);
        self::assertSame('S1', $batch->records[0]->parentCode);
        self::assertNull($batch->records[1]->parentCode);
    }

    public function test_csv_import_accepts_quoted_commas_and_escaped_quotes(): void
    {
        $csv = "code,label\r\n001,\"Fixture, \"\"North\"\" district\"\r\n";
        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.district', 4, 'synthetic-quoted-source', $csv,
        );

        self::assertSame('Fixture, "North" district', $batch->records[0]->label);
        self::assertSame(hash('sha256', $csv), $batch->sourceDigest);
    }

    public function test_csv_import_accepts_utf8_bom_without_changing_source_provenance(): void
    {
        $csv = "\xEF\xBB\xBFcode,label\r\n001,Fixture District\r\n";
        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.district', 4, 'synthetic-bom-source', $csv,
        );

        self::assertSame('001', $batch->records[0]->code);
        self::assertSame('Fixture District', $batch->records[0]->label);
        self::assertSame(hash('sha256', $csv), $batch->sourceDigest);
    }

    public function test_csv_import_rejects_unknown_columns_and_malformed_rows(): void
    {
        $importer = new IndianReferenceDataImporter;
        foreach ([
            "code,label,source\nA,Fixture,synthetic\n",
            "code,label,parent_code\nA,Fixture\n",
            "code,label\n,Fixture\n",
            "code,label\nFixture,\n",
            "code,label\nA,broken\"quote\n",
            "code,label\n\"unterminated,Fixture\n",
            "code,label\n\"closed\"trailing,Fixture\n",
        ] as $csv) {
            try {
                $importer->importCsv('india.reference', 1, 'synthetic-test-source', $csv);
                self::fail('Invalid reference-data CSV was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_import_rejects_ascii_controls_in_source_reference_codes_labels_and_parent_codes(): void
    {
        $importer = new IndianReferenceDataImporter;
        $cases = [
            ['source' => "source\x1Bname", 'csv' => "code,label\nA,Fixture\n"],
            ['source' => 'synthetic-source', 'csv' => "code,label\nA\x1B,Fixture\n"],
            ['source' => 'synthetic-source', 'csv' => "code,label\nA,Fixture\x07\n"],
            ['source' => 'synthetic-source', 'csv' => "code,label,parent_code\nA,Fixture,P\x0B\nP,Parent,\n"],
        ];

        foreach ($cases as $case) {
            try {
                $importer->importCsv('india.reference', 1, $case['source'], $case['csv']);
                self::fail('Reference data containing ASCII controls was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_import_rejects_duplicate_codes_unknown_columns_and_parent_cycles(): void
    {
        $importer = new IndianReferenceDataImporter;
        $cases = [
            "code,label\n01,One\n01,Duplicate\n",
            "code,label,unexpected\n01,One,value\n",
            "code,label,parent_code\nA,A,B\nB,B,A\n",
            "code,label,parent_code\nA,Orphan child,missing-parent\n",
        ];

        foreach ($cases as $csv) {
            try {
                $importer->importCsv('india.reference', 1, 'synthetic-test-source', $csv);
                self::fail('Invalid reference data was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_import_accepts_a_long_valid_parent_chain(): void
    {
        $rows = ["code,label,parent_code\n"];
        for ($index = 0; $index < 1200; $index++) {
            $code = 'node-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT);
            $parent = $index === 0 ? '' : 'node-'.str_pad((string) ($index - 1), 4, '0', STR_PAD_LEFT);
            $rows[] = $code.',Node '.$index.','.$parent."\n";
        }

        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.reference', 1, 'synthetic-long-chain', implode('', $rows),
        );

        self::assertCount(1200, $batch->records);
        self::assertSame('node-1199', $batch->records[1199]->code);
    }

    public function test_canonical_snapshot_reconstruction_enforces_the_import_record_limit(): void
    {
        $records = array_fill(0, ReferenceDataImportBatch::MAX_RECORDS + 1, [
            'dataset' => 'india.reference', 'code' => 'A', 'label' => 'Fixture', 'parent_code' => null,
        ]);
        $snapshot = json_encode([
            'dataset' => 'india.reference', 'version' => 1, 'source_reference' => 'synthetic-test-source',
            'source_digest' => str_repeat('a', 64), 'records' => $records,
        ], JSON_THROW_ON_ERROR);

        $this->expectExceptionMessage('Reference-data snapshot is unavailable.');
        ReferenceDataImportBatch::fromCanonicalJson($snapshot);
    }

    public function test_csv_import_preserves_numeric_codes_as_source_strings_and_binds_digest_to_bytes(): void
    {
        $csv = "code,label\n110001,Delhi\n";
        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.pin_code', 1, 'synthetic-pin-source', $csv,
        );

        self::assertSame('110001', $batch->records[0]->code);
        self::assertSame(hash('sha256', $csv), $batch->sourceDigest);
    }

    public function test_batch_cannot_be_constructed_from_caller_supplied_digest_and_rows(): void
    {
        $constructor = (new ReflectionClass(ReferenceDataImportBatch::class))->getConstructor();

        self::assertNotNull($constructor);
        self::assertFalse($constructor->isPublic());
    }
}
