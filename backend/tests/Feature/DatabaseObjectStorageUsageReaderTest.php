<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\DatabaseObjectStorageUsageReader;
use App\Application\Storage\FailClosedObjectStorageLogicalDatabaseUsageReader;
use App\Application\Storage\ObjectStorageLogicalDatabaseUsageEvidence;
use App\Application\Storage\ObjectStorageLogicalDatabaseUsageReader;
use App\Application\Storage\ObjectStorageLogicalFileUsageReader;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DatabaseObjectStorageUsageReaderTest extends TestCase
{
    public function test_combined_usage_requires_independent_file_and_database_attribution(): void
    {
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $reader = new DatabaseObjectStorageUsageReader(
            new class implements ObjectStorageLogicalFileUsageReader
            {
                public function forContext(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): int
                {
                    return 12;
                }
            },
            new class($context) implements ObjectStorageLogicalDatabaseUsageReader
            {
                public function __construct(private readonly CanonicalIdentifier $context) {}

                public function forContext(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): ObjectStorageLogicalDatabaseUsageEvidence
                {
                    return new ObjectStorageLogicalDatabaseUsageEvidence(
                        $contextKind, $this->context, CanonicalIdentifier::generate(), 'logical-db.policy', 3, 30,
                        'metering.source', CanonicalIdentifier::generate(), CarbonImmutable::now('UTC'),
                    );
                }
            },
        );

        $snapshot = $reader->forContext('main', $context, $actor, 'read attributable storage usage');

        self::assertSame(12, $snapshot->logicalFileBytes);
        self::assertSame(30, $snapshot->logicalDatabaseBytes);
        self::assertSame('logical-db.policy', $snapshot->logicalDatabaseMeasurement->policyReference);
        self::assertSame('metering.source', $snapshot->logicalDatabaseMeasurement->sourceReference);
        self::assertSame(42, $snapshot->totalLogicalBytes());
    }

    public function test_default_database_attribution_keeps_combined_usage_fail_closed(): void
    {
        $reader = new DatabaseObjectStorageUsageReader(
            new class implements ObjectStorageLogicalFileUsageReader
            {
                public function forContext(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): int
                {
                    return 12;
                }
            },
            new FailClosedObjectStorageLogicalDatabaseUsageReader,
        );

        $this->expectException(InvalidArgumentException::class);
        $reader->forContext('main', CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            'read unavailable database usage');
    }
}
