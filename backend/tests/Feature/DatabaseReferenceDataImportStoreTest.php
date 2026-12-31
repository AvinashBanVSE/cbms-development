<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Configuration\ReferenceData\DatabaseReferenceDataImportStore;
use App\Application\Configuration\ReferenceData\IndianReferenceDataImporter;
use App\Application\Configuration\ReferenceData\ReferenceDataImportBatch;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseReferenceDataImportStoreTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<string> */
    private array $operations = [];

    private bool $rejectChanges = false;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        $this->operations[] = $operation;
        if ($this->rejectChanges) {
            throw new InvalidArgumentException('Reference data staging authority is unavailable.');
        }
    }

    public function test_stage_is_idempotent_and_never_marks_imported_rows_effective(): void
    {
        $store = $this->store();
        $batch = $this->batch();

        $first = $this->stage($store, $batch, 'stage source batch');
        $second = $this->stage($store, $batch, 'repeat source batch');

        self::assertSame($first, $second);
        self::assertSame($first, CanonicalIdentifier::fromString($first)->value);
        self::assertSame(1, DB::table('platform_reference_data_import_batches')
            ->where('dataset', 'india.district')->where('version', 4)->count());
        self::assertSame('staged', DB::table('platform_reference_data_import_batches')->where('id', $first)->value('state'));
        self::assertNotNull(DB::table('platform_reference_data_import_batches')->where('id', $first)->value('actor_reference'));
        self::assertSame('stage source batch', DB::table('platform_reference_data_import_batches')->where('id', $first)->value('reason'));
        self::assertSame(['platform_reference_data.stage_import', 'platform_reference_data.stage_import'], $this->operations);
    }

    public function test_same_dataset_version_cannot_be_reused_for_different_provenance_or_content(): void
    {
        $store = $this->store();
        $this->stage($store, $this->batch(), 'stage first version');
        $conflict = (new IndianReferenceDataImporter)->import(
            'india.district', 4, 'different-source', str_repeat('b', 64),
            [['code' => '001', 'label' => 'Different district']],
        );

        $this->expectExceptionMessage('Reference-data dataset version already has different staged content.');
        $this->stage($store, $conflict, 'reject conflicting version');
    }

    public function test_untrusted_batch_snapshot_cannot_be_changed_after_staging(): void
    {
        $store = $this->store();
        $id = $this->stage($store, $this->batch(), 'stage immutable batch');

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('platform_reference_data_import_batches')->where('id', $id)->update(['state' => 'active']);
    }

    public function test_staging_authority_rejection_writes_no_batch(): void
    {
        $this->rejectChanges = true;
        try {
            $this->stage($this->store(), $this->batch(), 'unauthorized stage attempt');
            self::fail('An unauthorized reference-data staging attempt was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Reference data staging authority is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('platform_reference_data_import_batches')->count());
    }

    private function store(): DatabaseReferenceDataImportStore
    {
        return new DatabaseReferenceDataImportStore($this);
    }

    private function stage(DatabaseReferenceDataImportStore $store, ReferenceDataImportBatch $batch, string $reason): string
    {
        return $store->stage($batch, CanonicalIdentifier::generate(), $reason);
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
