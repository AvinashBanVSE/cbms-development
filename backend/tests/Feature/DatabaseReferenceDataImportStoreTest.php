<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Configuration\ReferenceData\DatabaseReferenceDataImportStore;
use App\Application\Configuration\ReferenceData\IndianReferenceDataImporter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseReferenceDataImportStoreTest extends TestCase
{
    use DatabaseTransactions;

    public function test_stage_is_idempotent_and_never_marks_imported_rows_effective(): void
    {
        $store = new DatabaseReferenceDataImportStore;
        $batch = $this->batch();

        $first = $store->stage($batch);
        $second = $store->stage($batch);

        self::assertSame($first, $second);
        self::assertSame(1, DB::table('platform_reference_data_import_batches')
            ->where('dataset', 'india.district')->where('version', 4)->count());
        self::assertSame('staged', DB::table('platform_reference_data_import_batches')->where('id', $first)->value('state'));
    }

    public function test_same_dataset_version_cannot_be_reused_for_different_provenance_or_content(): void
    {
        $store = new DatabaseReferenceDataImportStore;
        $store->stage($this->batch());
        $conflict = (new IndianReferenceDataImporter)->import(
            'india.district', 4, 'different-source', str_repeat('b', 64),
            [['code' => '001', 'label' => 'Different district']],
        );

        $this->expectExceptionMessage('Reference-data dataset version already has different staged content.');
        $store->stage($conflict);
    }

    public function test_untrusted_batch_snapshot_cannot_be_changed_after_staging(): void
    {
        $store = new DatabaseReferenceDataImportStore;
        $id = $store->stage($this->batch());

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('platform_reference_data_import_batches')->where('id', $id)->update(['state' => 'active']);
    }

    private function batch(): \App\Application\Configuration\ReferenceData\ReferenceDataImportBatch
    {
        return (new IndianReferenceDataImporter)->import(
            'india.district', 4, 'synthetic-source-fixture', str_repeat('a', 64), [
                ['code' => '001', 'label' => 'Synthetic first district', 'parent_code' => 'S1'],
                ['code' => 'S1', 'label' => 'Synthetic state'],
            ],
        );
    }
}
