<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Configuration\ReferenceData\IndianReferenceDataImporter;
use App\Application\Configuration\ReferenceData\ReferenceDataImportBatch;
use App\Application\Configuration\ReferenceData\ReferenceDataImportRecord;
use App\Application\Configuration\ReferenceData\ReferenceDataImportStagingService;
use App\Application\Configuration\ReferenceData\ReferenceDataImportStore;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ReferenceDataImportStagingServiceTest extends TestCase
{
    public function test_validated_csv_is_staged_with_derived_source_digest_and_exact_actor(): void
    {
        $actor = CanonicalIdentifier::generate();
        $store = new class implements ReferenceDataImportStore
        {
            public ?ReferenceDataImportBatch $batch = null;

            public ?CanonicalIdentifier $actor = null;

            public ?string $reason = null;

            public function stage(ReferenceDataImportBatch $batch, CanonicalIdentifier $actor, string $reason): string
            {
                $this->batch = $batch;
                $this->actor = $actor;
                $this->reason = $reason;

                return 'staged-batch-reference';
            }
        };
        $service = new ReferenceDataImportStagingService(new IndianReferenceDataImporter, $store);
        $csv = "code,label,parent_code\nS1,Synthetic State,\nD1,Synthetic District,S1\n";

        $result = $service->stageCsv('india.district', 3, 'synthetic-test-source', $csv, $actor, 'stage validated source');

        self::assertSame('staged-batch-reference', $result);
        $batch = $store->batch;
        self::assertInstanceOf(ReferenceDataImportBatch::class, $batch);
        self::assertSame('india.district', $batch->dataset);
        self::assertSame(3, $batch->version);
        self::assertSame(hash('sha256', $csv), $batch->sourceDigest);
        self::assertSame(['S1', 'D1'], array_map(
            static fn (ReferenceDataImportRecord $record): string => $record->code,
            $batch->records,
        ));
        self::assertSame($actor->value, $store->actor?->value);
        self::assertSame('stage validated source', $store->reason);
    }

    public function test_invalid_csv_is_rejected_before_the_staging_store_is_called(): void
    {
        $store = new class implements ReferenceDataImportStore
        {
            public int $calls = 0;

            public function stage(ReferenceDataImportBatch $batch, CanonicalIdentifier $actor, string $reason): string
            {
                $this->calls++;

                return 'unexpected';
            }
        };
        $service = new ReferenceDataImportStagingService(new IndianReferenceDataImporter, $store);

        try {
            $service->stageCsv(
                'india.district', 3, 'synthetic-test-source', "code,label,parent_code\nD1,Orphan,MISSING\n",
                CanonicalIdentifier::generate(), 'reject invalid reference rows',
            );
            self::fail('Invalid CSV was staged.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $store->calls);
        }
    }

    public function test_source_byte_limit_is_enforced_before_csv_parsing(): void
    {
        $this->expectExceptionMessage('Reference-data CSV source is unavailable.');
        (new IndianReferenceDataImporter)->importCsv(
            'india.district', 3, 'synthetic-test-source', str_repeat('x', ReferenceDataImportBatch::MAX_SOURCE_BYTES + 1),
        );
    }

    public function test_record_limit_is_rejected_before_the_staging_store_is_called(): void
    {
        $store = new class implements ReferenceDataImportStore
        {
            public int $calls = 0;

            public function stage(ReferenceDataImportBatch $batch, CanonicalIdentifier $actor, string $reason): string
            {
                $this->calls++;

                return 'unexpected';
            }
        };
        $service = new ReferenceDataImportStagingService(new IndianReferenceDataImporter, $store);
        $csv = "code,label\n".implode('', array_map(
            static fn (int $number): string => 'D'.$number.',Synthetic district'.$number."\n",
            range(1, ReferenceDataImportBatch::MAX_RECORDS + 1),
        ));

        try {
            $service->stageCsv(
                'india.district', 3, 'synthetic-test-source', $csv,
                CanonicalIdentifier::generate(), 'reject oversized record batch',
            );
            self::fail('An over-limit reference-data batch was staged.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Reference-data import record limit exceeded.', $exception->getMessage());
            self::assertSame(0, $store->calls);
        }
    }
}
