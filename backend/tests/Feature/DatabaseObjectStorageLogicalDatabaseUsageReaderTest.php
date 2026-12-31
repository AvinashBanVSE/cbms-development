<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\DatabaseObjectStorageLogicalDatabaseUsageReader;
use App\Application\Storage\ObjectStorageLogicalDatabaseUsageEvidence;
use App\Application\Storage\ObjectStorageLogicalDatabaseUsageEvidenceProvider;
use App\Application\Storage\ObjectStorageUsageAccessAuthorizer;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DatabaseObjectStorageLogicalDatabaseUsageReaderTest extends TestCase
{
    public function test_usage_rejects_control_characters_in_audit_reason_before_authorization_or_measurement(): void
    {
        $reader = new DatabaseObjectStorageLogicalDatabaseUsageReader(
            new class implements ObjectStorageLogicalDatabaseUsageEvidenceProvider
            {
                public function evidenceForContext(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): ObjectStorageLogicalDatabaseUsageEvidence
                {
                    throw new \RuntimeException('Invalid reason reached the measurement provider.');
                }
            },
            new class implements ObjectStorageUsageAccessAuthorizer
            {
                public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void
                {
                    throw new \RuntimeException('Invalid reason reached the access authorizer.');
                }
            },
        );
        foreach (["line\nbreak", "line\rbreak", "nul\0byte", "control\x01byte", "del\x7Fbyte"] as $reason) {
            try {
                $reader->forContext('main', CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $reason);
                self::fail('A control character was accepted in a logical database usage reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage logical database usage request unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_returns_only_exact_context_bound_logical_measurement_evidence(): void
    {
        $context = CanonicalIdentifier::generate();
        $reader = new DatabaseObjectStorageLogicalDatabaseUsageReader(
            new class($context) implements ObjectStorageLogicalDatabaseUsageEvidenceProvider
            {
                public function __construct(private readonly CanonicalIdentifier $context) {}

                public function evidenceForContext(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): ObjectStorageLogicalDatabaseUsageEvidence
                {
                    return new ObjectStorageLogicalDatabaseUsageEvidence(
                        $contextKind, $this->context, CanonicalIdentifier::generate(), 'logical-db.policy', 1, 4096,
                        'isolated.logical-db.source', CanonicalIdentifier::generate(), CarbonImmutable::now(),
                    );
                }
            },
            new class implements ObjectStorageUsageAccessAuthorizer
            {
                public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
            },
        );

        $measurement = $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'read logical database evidence');
        self::assertSame(4096, $measurement->logicalBytes);
        self::assertSame('logical-db.policy', $measurement->policyReference);
        self::assertSame('isolated.logical-db.source', $measurement->sourceReference);
    }

    public function test_access_is_revalidated_after_external_measurement(): void
    {
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $authorizer = new class implements ObjectStorageUsageAccessAuthorizer
        {
            public int $calls = 0;

            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor,
                string $reason): void
            {
                if (++$this->calls === 2) {
                    throw new InvalidArgumentException('Object storage usage access changed during measurement.');
                }
            }
        };
        $reader = new DatabaseObjectStorageLogicalDatabaseUsageReader(
            new class($context) implements ObjectStorageLogicalDatabaseUsageEvidenceProvider
            {
                public function __construct(private readonly CanonicalIdentifier $context) {}

                public function evidenceForContext(string $contextKind, CanonicalIdentifier $context,
                    CanonicalIdentifier $actor, string $reason): ObjectStorageLogicalDatabaseUsageEvidence
                {
                    return new ObjectStorageLogicalDatabaseUsageEvidence(
                        $contextKind, $this->context, CanonicalIdentifier::generate(), 'logical-db.policy', 1, 4096,
                        'isolated.logical-db.source', CanonicalIdentifier::generate(), CarbonImmutable::now(),
                    );
                }
            },
            $authorizer,
        );

        $this->expectExceptionMessage('usage access changed during measurement');
        $reader->forContext('main', $context, $actor, 'revalidate logical database usage access');
    }

    public function test_mismatched_context_evidence_fails_closed(): void
    {
        $reader = new DatabaseObjectStorageLogicalDatabaseUsageReader(
            new class implements ObjectStorageLogicalDatabaseUsageEvidenceProvider
            {
                public function evidenceForContext(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): ObjectStorageLogicalDatabaseUsageEvidence
                {
                    return new ObjectStorageLogicalDatabaseUsageEvidence(
                        $contextKind, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'logical-db.policy', 1, 4096,
                        'isolated.logical-db.source', CanonicalIdentifier::generate(), CarbonImmutable::now(),
                    );
                }
            },
            new class implements ObjectStorageUsageAccessAuthorizer
            {
                public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
            },
        );

        $this->expectExceptionMessage('measurement context mismatch');
        $reader->forContext('main', CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'reject foreign evidence');
    }

    public function test_future_dated_measurement_evidence_is_rejected(): void
    {
        $context = CanonicalIdentifier::generate();
        $reader = new DatabaseObjectStorageLogicalDatabaseUsageReader(
            new class($context) implements ObjectStorageLogicalDatabaseUsageEvidenceProvider
            {
                public function __construct(private readonly CanonicalIdentifier $context) {}

                public function evidenceForContext(string $contextKind, CanonicalIdentifier $context,
                    CanonicalIdentifier $actor, string $reason): ObjectStorageLogicalDatabaseUsageEvidence
                {
                    return new ObjectStorageLogicalDatabaseUsageEvidence(
                        $contextKind, $this->context, CanonicalIdentifier::generate(), 'logical-db.policy', 1, 4096,
                        'isolated.logical-db.source', CanonicalIdentifier::generate(), CarbonImmutable::now('UTC')->addSecond(),
                    );
                }
            },
            new class implements ObjectStorageUsageAccessAuthorizer
            {
                public function authorize(string $contextKind, CanonicalIdentifier $context,
                    CanonicalIdentifier $actor, string $reason): void {}
            },
        );

        $this->expectExceptionMessage('measurement time is unavailable');
        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject future measurement');
    }

    public function test_matching_context_identifier_with_wrong_context_kind_fails_closed(): void
    {
        $context = CanonicalIdentifier::generate();
        $reader = new DatabaseObjectStorageLogicalDatabaseUsageReader(
            new class implements ObjectStorageLogicalDatabaseUsageEvidenceProvider
            {
                public function evidenceForContext(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): ObjectStorageLogicalDatabaseUsageEvidence
                {
                    return new ObjectStorageLogicalDatabaseUsageEvidence(
                        'organization', $context, CanonicalIdentifier::generate(), 'logical-db.policy', 1, 4096,
                        'isolated.logical-db.source', CanonicalIdentifier::generate(), CarbonImmutable::now(),
                    );
                }
            },
            new class implements ObjectStorageUsageAccessAuthorizer
            {
                public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
            },
        );

        $this->expectExceptionMessage('measurement context mismatch');
        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject mismatched context kind');
    }

    public function test_invalid_measurement_policy_or_negative_bytes_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ObjectStorageLogicalDatabaseUsageEvidence(
            'main', CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'invalid policy!', 0, -1,
            'source', CanonicalIdentifier::generate(), CarbonImmutable::now(),
        );
    }
}
