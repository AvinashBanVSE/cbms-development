<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Configuration\ReferenceData\DatabaseReferenceDataActivationStore;
use App\Application\Configuration\ReferenceData\DatabaseReferenceDataImportStore;
use App\Application\Configuration\ReferenceData\IndianReferenceDataImporter;
use App\Application\Configuration\ReferenceData\ReferenceDataActiveSnapshot;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseReferenceDataActivationStoreTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<array{string,?string,string}> */
    private array $operations = [];

    private bool $rejectActivation = false;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        $this->operations[] = [$operation, ! isset($before['version']) ? null : (string) $before['version'], $reason];
        if ($operation === 'platform_reference_data.activate_snapshot' && $this->rejectActivation) {
            throw new InvalidArgumentException('Reference-data activation authority is unavailable.');
        }
    }

    public function test_activation_publishes_validated_snapshot_and_replays_same_request_idempotently(): void
    {
        $batch = $this->stage('india.district', 3, "code,label,parent_code\nS1,Synthetic State,\nD1,Synthetic District,S1\n");
        $actor = CanonicalIdentifier::generate();
        $request = CanonicalIdentifier::generate();
        $store = new DatabaseReferenceDataActivationStore($this);

        $first = $store->activate($batch, $actor, $request, 'activate validated synthetic test fixture');
        $lockName = 'platform-reference-data-activation:india.district';
        $datasetLockHeld = DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_locks
                WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND granted
                  AND objsubid = 1
                  AND classid::bigint = ((hashtextextended(?, 0) >> 32) & 4294967295)
                  AND objid::bigint = (hashtextextended(?, 0) & 4294967295)
            )
            SQL, [$lockName, $lockName]);
        self::assertTrue((bool) $datasetLockHeld, 'Activation must hold a lock even when no active pointer existed.');
        $replay = $store->activate($batch, $actor, $request, 'activate validated synthetic test fixture');

        self::assertSame($first->activationReference, $replay->activationReference);
        self::assertSame($first->activationReference, $store->current('india.district')?->activationReference);
        self::assertSame(3, $store->current('india.district')?->batch->version);
        self::assertSame(['S1', 'D1'], array_map(static fn ($record): string => $record->code,
            $store->current('india.district')?->batch->records ?? []));
        self::assertSame(1, DB::table('platform_reference_data_activations')->where('dataset', 'india.district')->count());
        self::assertSame($actor->value, $store->current('india.district')?->actor->value);
        self::assertSame([
            'platform_reference_data.stage_import',
            'platform_reference_data.activate_snapshot',
            'platform_reference_data.activate_snapshot',
        ], array_column($this->operations, 0));
    }

    public function test_stale_version_is_rejected_without_changing_current_snapshot(): void
    {
        $newer = $this->stage('india.pin', 5, "code,label\n000001,Synthetic PIN five\n");
        $older = $this->stage('india.pin', 4, "code,label\n000001,Synthetic PIN four\n");
        $store = new DatabaseReferenceDataActivationStore($this);
        $store->activate($newer, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'activate newer fixture');

        try {
            $store->activate($older, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'reject stale fixture');
            self::fail('A stale reference-data version was activated.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Reference-data activation version is stale.', $exception->getMessage());
        }

        self::assertSame(5, $store->current('india.pin')?->batch->version);
        self::assertSame(1, DB::table('platform_reference_data_activations')->where('dataset', 'india.pin')->count());
    }

    public function test_same_request_key_cannot_be_rebound_to_another_batch(): void
    {
        $first = $this->stage('india.state', 1, "code,label\nS1,Synthetic State one\n");
        $second = $this->stage('india.state', 2, "code,label\nS1,Synthetic State two\n");
        $store = new DatabaseReferenceDataActivationStore($this);
        $actor = CanonicalIdentifier::generate();
        $request = CanonicalIdentifier::generate();
        $store->activate($first, $actor, $request, 'activate first synthetic fixture');

        $this->expectExceptionMessage('Reference-data activation request key is already bound.');
        $store->activate($second, $actor, $request, 'activate first synthetic fixture');
    }

    public function test_authority_denial_leaves_no_activation_or_effective_pointer(): void
    {
        $batch = $this->stage('india.district', 3, "code,label\nD1,Synthetic District\n");
        $this->rejectActivation = true;

        try {
            (new DatabaseReferenceDataActivationStore($this))->activate(
                $batch, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'denied synthetic activation',
            );
            self::fail('An unauthorized reference-data activation was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Reference-data activation authority is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('platform_reference_data_activations')->count());
        self::assertSame(0, DB::table('platform_reference_data_active_versions')->count());
    }

    public function test_control_characters_in_activation_reason_are_rejected_before_authorization_or_persistence(): void
    {
        $batch = $this->stage('india.state', 1, "code,label\nS1,Synthetic State\n");
        $this->operations = [];
        $store = new DatabaseReferenceDataActivationStore($this);

        foreach (["invalid\x01reason", "invalid\x1Breason", "invalid\x7Freason"] as $reason) {
            try {
                $store->activate($batch, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $reason);
                self::fail('A reference-data activation reason containing a control character was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Reference-data activation reason is unavailable.', $exception->getMessage());
            }
        }

        self::assertSame([], $this->operations);
        self::assertSame(0, DB::table('platform_reference_data_activations')->count());
        self::assertSame(0, DB::table('platform_reference_data_active_versions')->count());
    }

    public function test_activation_history_cannot_be_rewritten_or_deleted(): void
    {
        $batch = $this->stage('india.state', 1, "code,label\nS1,Synthetic State\n");
        $store = new DatabaseReferenceDataActivationStore($this);
        $activation = $store->activate(
            $batch, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'activate immutable fixture',
        );

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('platform_reference_data_activations')->where('id', $activation->activationReference)->delete();
    }

    public function test_snapshot_reconstruction_rejects_unknown_or_missing_fields(): void
    {
        $this->expectExceptionMessage('Reference-data snapshot is unavailable.');
        \App\Application\Configuration\ReferenceData\ReferenceDataImportBatch::fromCanonicalJson(
            '{"dataset":"india.state","version":1,"source_reference":"test","source_digest":"'.str_repeat('a', 64).'","records":[],"extra":true}',
        );
    }

    private function stage(string $dataset, int $version, string $csv): CanonicalIdentifier
    {
        $batch = (new IndianReferenceDataImporter)->importCsv($dataset, $version, 'synthetic-test-source', $csv);
        $id = (new DatabaseReferenceDataImportStore($this))->stage(
            $batch, CanonicalIdentifier::generate(), 'stage synthetic fixture for activation test',
        );

        return CanonicalIdentifier::fromString($id);
    }
}
