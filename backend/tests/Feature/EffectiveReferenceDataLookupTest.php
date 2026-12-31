<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Configuration\ReferenceData\EffectiveReferenceDataLookup;
use App\Application\Configuration\ReferenceData\IndianReferenceDataImporter;
use App\Application\Configuration\ReferenceData\ReferenceDataActivationStore;
use App\Application\Configuration\ReferenceData\ReferenceDataActiveSnapshot;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

final class EffectiveReferenceDataLookupTest extends TestCase
{
    public function test_lookup_returns_only_a_record_from_the_current_activated_version(): void
    {
        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.district', 4, 'synthetic-test-source', "code,label,parent_code\nS1,Synthetic State,\nD4,Synthetic District,S1\n",
        );
        $activation = new class($batch) implements ReferenceDataActivationStore {
            public function __construct(private readonly \App\Application\Configuration\ReferenceData\ReferenceDataImportBatch $batch) {}
            public function activate(CanonicalIdentifier $batchReference, CanonicalIdentifier $actor, CanonicalIdentifier $requestKey, string $reason): ReferenceDataActiveSnapshot
            {
                throw new \LogicException('Lookup must not activate source data.');
            }
            public function current(string $dataset): ?ReferenceDataActiveSnapshot
            {
                if ($dataset !== $this->batch->dataset) {
                    return null;
                }
                return new ReferenceDataActiveSnapshot(
                    'activation:test', $this->batch, null, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
                    'synthetic activated fixture', CarbonImmutable::parse('2026-01-01T00:00:00Z'),
                );
            }
        };

        $lookup = new EffectiveReferenceDataLookup($activation);

        self::assertSame('D4', $lookup->find('india.district', 'D4')?->code);
        self::assertSame('S1', $lookup->find('india.district', 'D4')?->parentCode);
        self::assertNull($lookup->find('india.district', 'not-present'));
        self::assertNull($lookup->find('india.state', 'D4'));
    }

    public function test_invalid_lookup_keys_are_rejected_before_reading(): void
    {
        $activation = new class implements ReferenceDataActivationStore {
            public function activate(CanonicalIdentifier $batchReference, CanonicalIdentifier $actor, CanonicalIdentifier $requestKey, string $reason): ReferenceDataActiveSnapshot
            {
                throw new \LogicException('Lookup must not activate source data.');
            }
            public function current(string $dataset): ?ReferenceDataActiveSnapshot
            {
                throw new \LogicException('Invalid keys must not reach the active snapshot reader.');
            }
        };

        $this->expectException(InvalidArgumentException::class);
        (new EffectiveReferenceDataLookup($activation))->find('india.state', "bad\ncode");
    }

    public function test_lookup_rejects_an_active_snapshot_for_a_different_dataset(): void
    {
        $batch = (new IndianReferenceDataImporter)->importCsv(
            'india.state', 2, 'synthetic-test-source', "code,label,parent_code\nS1,Synthetic State,\n",
        );
        $activation = new class($batch) implements ReferenceDataActivationStore {
            public function __construct(private readonly \App\Application\Configuration\ReferenceData\ReferenceDataImportBatch $batch) {}
            public function activate(CanonicalIdentifier $batchReference, CanonicalIdentifier $actor, CanonicalIdentifier $requestKey, string $reason): ReferenceDataActiveSnapshot
            {
                throw new \LogicException('Lookup must not activate source data.');
            }
            public function current(string $dataset): ?ReferenceDataActiveSnapshot
            {
                return new ReferenceDataActiveSnapshot(
                    'activation:mismatched-dataset', $this->batch, null, CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(), 'synthetic activated fixture', CarbonImmutable::parse('2026-01-01T00:00:00Z'),
                );
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Effective reference-data evidence is inconsistent.');
        (new EffectiveReferenceDataLookup($activation))->find('india.district', 'S1');
    }
}
