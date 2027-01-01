<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\DatabaseObjectStorageLogicalFileUsageReader;
use App\Application\Storage\ObjectStorageScannerQualification;
use App\Application\Storage\ObjectStorageScannerQualificationReader;
use App\Application\Storage\ObjectStorageUsageAccessAuthorizer;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseObjectStorageLogicalFileUsageReaderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_usage_rejects_control_characters_in_audit_reason_before_authorization(): void
    {
        $reader = new DatabaseObjectStorageLogicalFileUsageReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void
            {
                throw new \RuntimeException('Invalid reason reached the access authorizer.');
            }
        });
        foreach (["line\nbreak", "line\rbreak", "nul\0byte", "control\x01byte", "del\x7Fbyte"] as $reason) {
            try {
                $reader->forContext('main', CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $reason);
                self::fail('A control character was accepted in a logical file usage reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage operation reason unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_usage_rejects_unknown_context_kind_before_authorization_or_database_access(): void
    {
        $reader = new DatabaseObjectStorageLogicalFileUsageReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void
            {
                throw new \RuntimeException('Unknown context reached the access authorizer.');
            }
        });

        try {
            $reader->forContext('unregistered', CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(), 'reject unknown storage context');
            self::fail('An unknown storage context was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage usage context is unavailable.', $exception->getMessage());
        }
    }

    public function test_current_committed_versions_are_counted_once_per_logical_identity(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:original', 'original', $context, 'document:01', 2, 12);
        $this->insertObject('object:replica', 'replica', $context, 'document:01', 1, 12);
        $this->insertObject('object:other', 'original', $context, 'document:02', 1, 30);

        $reader = $this->qualifiedReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
        });

        self::assertSame(42, $reader->forContext(
            'main', $context,
            CanonicalIdentifier::generate(),
            'calculate logical file usage',
        ));
    }

    public function test_access_is_revalidated_after_usage_aggregation(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:revoked-during-read', 'original', $context, 'document:revoked', 1, 12);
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
        $reader = $this->qualifiedReader($authorizer);

        $this->expectExceptionMessage('usage access changed during measurement');
        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'revalidate logical file usage access');
    }

    public function test_usage_isolated_by_exact_context_kind_even_when_ids_match(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:main', 'original', $context, 'main-document:01', 1, 12);
        $this->insertObject('object:organization', 'original', $context, 'org-document:01', 1, 30, contextKind: 'organization');
        $reader = $this->qualifiedReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
        });

        self::assertSame(12, $reader->forContext('main', $context, CanonicalIdentifier::generate(),
            'exclude another context kind with a matching identifier'));
    }

    public function test_usage_requires_current_version_to_be_committed_and_scanned(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:uncertain', 'original', $context, 'document:01', 1, 12, 'uncertain');

        $reader = $this->qualifiedReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
        });

        $this->expectExceptionMessage('logical file evidence unavailable');

        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject uncertain usage');
    }

    public function test_usage_requires_persisted_scan_evidence_and_scanner_identity(): void
    {
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject('object:unbound-scan', 'original', $context, 'document:unbound-scan', 1, 12);
        DB::table('object_storage_versions')->where('object_id', $object->value)->update([
            'scan_evidence_reference' => null,
            'scanner_reference' => null,
            'scanner_version' => null,
        ]);
        $reader = $this->qualifiedReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
        });

        $this->expectExceptionMessage('logical file evidence unavailable');
        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject incomplete scan evidence');
    }

    public function test_conflicting_duplicate_logical_sizes_fail_closed(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:first', 'original', $context, 'document:01', 1, 12);
        $this->insertObject('object:second', 'replica', $context, 'document:01', 1, 13);

        $reader = $this->qualifiedReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
        });

        $this->expectExceptionMessage('duplicate logical size conflict');

        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject conflicting attribution');
    }

    public function test_usage_rejects_scan_evidence_from_a_stale_scanner_qualification(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:stale-scanner', 'original', $context, 'document:stale', 1, 12);
        $access = new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor,
                string $reason): void {}
        };
        $qualifications = new class implements ObjectStorageScannerQualificationReader
        {
            public function current(): ?ObjectStorageScannerQualification
            {
                return new ObjectStorageScannerQualification('scanner:synthetic', 'v2');
            }
        };
        $reader = new DatabaseObjectStorageLogicalFileUsageReader($access, $qualifications);

        $this->expectExceptionMessage('scanner qualification is stale');
        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject stale scanner evidence');
    }

    public function test_usage_fails_closed_when_current_scanner_qualification_is_unavailable(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:qualification-unavailable', 'original', $context,
            'document:qualification-unavailable', 1, 12);
        $access = new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor,
                string $reason): void {}
        };
        $reader = new DatabaseObjectStorageLogicalFileUsageReader($access);

        $this->expectExceptionMessage('Object storage scanner qualification is unavailable.');
        $reader->forContext('main', $context, CanonicalIdentifier::generate(),
            'reject usage without current scanner qualification');
    }

    public function test_usage_revalidates_scanner_qualification_before_disclosure(): void
    {
        $context = CanonicalIdentifier::generate();
        $this->insertObject('object:qualification-change', 'original', $context, 'document:qualification-change', 1, 12);
        $access = new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor,
                string $reason): void {}
        };
        $qualifications = new class implements ObjectStorageScannerQualificationReader
        {
            private int $calls = 0;

            public function current(): ?ObjectStorageScannerQualification
            {
                return new ObjectStorageScannerQualification('scanner:synthetic', ++$this->calls === 1 ? 'v1' : 'v2');
            }
        };
        $reader = new DatabaseObjectStorageLogicalFileUsageReader($access, $qualifications);

        $this->expectExceptionMessage('qualification changed during measurement');
        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject qualification race');
    }

    public function test_missing_logical_attribution_fails_closed_for_stored_object(): void
    {
        $context = CanonicalIdentifier::generate();
        $objectId = CanonicalIdentifier::generate();
        DB::table('object_storage_objects')->insert([
            'id' => $objectId->value,
            'scope' => 'main.portal',
            'stable_reference' => 'object:unbound',
            'logical_scope' => null,
            'logical_reference' => null,
            'kind' => 'original',
            'context_kind' => 'main',
            'context_id' => $context->value,
            'current_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('object_storage_versions')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'object_id' => $objectId->value,
            'version' => 1,
            'content_length' => 12,
            'sha256' => str_repeat('a', 64),
            'format_version' => 'object.v1',
            'encrypted' => true,
            'encryption_key_reference' => 'key:object-01',
            'operation_state' => 'committed',
            'scan_state' => 'passed',
            'scan_evidence_reference' => 'scan-evidence:synthetic',
            'scanner_reference' => 'scanner:synthetic',
            'scanner_version' => 'v1',
            'version_reference' => null,
            'evidence_reference' => null,
            'created_at' => now(),
        ]);

        $reader = new DatabaseObjectStorageLogicalFileUsageReader(new class implements ObjectStorageUsageAccessAuthorizer
        {
            public function authorize(string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void {}
        });

        $this->expectExceptionMessage('logical file attribution unavailable');

        $reader->forContext('main', $context, CanonicalIdentifier::generate(), 'reject unbound usage');
    }

    private function insertObject(
        string $reference,
        string $kind,
        CanonicalIdentifier $context,
        string $logicalReference,
        int $version,
        int $bytes,
        string $operationState = 'committed',
        string $contextKind = 'main',
    ): CanonicalIdentifier {
        $objectId = CanonicalIdentifier::generate();
        DB::table('object_storage_objects')->insert([
            'id' => $objectId->value,
            'scope' => 'main.portal',
            'stable_reference' => $reference,
            'logical_scope' => 'main.portal',
            'logical_reference' => $logicalReference,
            'kind' => $kind,
            'context_kind' => $contextKind,
            'context_id' => $context->value,
            'current_version' => $version,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('object_storage_versions')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'object_id' => $objectId->value,
            'version' => $version,
            'content_length' => $bytes,
            'sha256' => str_repeat('a', 64),
            'format_version' => 'object.v1',
            'encrypted' => true,
            'encryption_key_reference' => 'key:object-01',
            'operation_state' => $operationState,
            'scan_state' => 'passed',
            'scan_evidence_reference' => 'scan-evidence:'.hash('sha256', $reference),
            'scanner_reference' => 'scanner:synthetic',
            'scanner_version' => 'v1',
            'version_reference' => null,
            'evidence_reference' => null,
            'created_at' => now(),
        ]);

        return $objectId;
    }

    private function qualifiedReader(ObjectStorageUsageAccessAuthorizer $access): DatabaseObjectStorageLogicalFileUsageReader
    {
        return new DatabaseObjectStorageLogicalFileUsageReader($access, new class implements ObjectStorageScannerQualificationReader
        {
            public function current(): ?ObjectStorageScannerQualification
            {
                return new ObjectStorageScannerQualification('scanner:synthetic', 'v1');
            }
        });
    }
}
