<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\DatabaseObjectStorageMetadataRepository;
use App\Application\Storage\ObjectStorageAccessAuthorizer;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageContentScanResult;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageMetadataSearch;
use App\Application\Storage\ObjectStorageMetadataSnapshot;
use App\Application\Storage\ObjectStorageMetadataVersion;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class ObjectStorageMetadataRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_metadata_authorization_runs_inside_shared_security_fence_for_reads_and_writes(): void
    {
        $authorizationOperations = [];
        $access = new class($authorizationOperations) implements ObjectStorageAccessAuthorizer
        {
            /** @param list<string> $operations */
            public function __construct(private array &$operations) {}

            public function authorize(ObjectStorageAccessRequest $request): void
            {
                if (DB::transactionLevel() < 1) {
                    throw new InvalidArgumentException('Metadata authorization requires its transaction.');
                }
                SecurityChangeFence::assertHeld();
                $this->operations[] = $request->purpose;
            }
        };
        $repository = new DatabaseObjectStorageMetadataRepository($access);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JFENCED');
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, 16, str_repeat('c', 64),
            'object.v1', false,
        );

        $repository->registerObject(
            $reference, ObjectStorageObjectKind::Original, 'main', $context, $actor,
            'register fenced metadata',
        );
        $repository->appendVersion(
            $reference,
            $request,
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed, $reference, $request->operationId,
                'version:01JFENCED', 'evidence:01JFENCED',
            ),
            $this->passedScan($request, ObjectStorageFileName::fromString('fenced.pdf'), 'scan:01JFENCED'),
            ObjectStorageFileName::fromString('fenced.pdf'), 'application/pdf', $context, $actor,
            'append fenced metadata version',
        );
        $repository->inspect($reference, $context, $actor, 'inspect fenced metadata');
        $repository->history($reference, $context, $actor, 'read fenced metadata history');

        self::assertSame([
            'storage.metadata.register', 'storage.metadata.append_version',
            'storage.metadata.inspect', 'storage.metadata.history',
        ], $authorizationOperations);
    }

    public function test_object_metadata_register_append_inspect_and_history_preserve_logical_bindings(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JSTORAGE');
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, 128, str_repeat('b', 64),
            'object.v1', true, 'key:object-01',
        );
        $operation = $request->operationId;

        $object = $repository->registerObject(
            $reference, ObjectStorageObjectKind::Original, 'main', $context, $actor,
            'register original object metadata',
        );
        $version = $repository->appendVersion(
            $reference,
            $request,
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed, $reference, $operation,
                'version:01JSTORAGE', 'evidence:01JSTORAGE',
            ),
            $this->passedScan($request, ObjectStorageFileName::fromString('invoice.pdf'), 'scan:01JSTORAGE'),
            ObjectStorageFileName::fromString('invoice.pdf'),
            'application/pdf',
            $context, $actor, 'append original object version',
        );

        $snapshot = $repository->inspect($reference, $context, $actor, 'inspect original object metadata');
        $history = $repository->history($reference, $context, $actor, 'read original object history');

        self::assertSame($object->value, $snapshot->id->value);
        self::assertSame(1, $version);
        self::assertSame(1, $snapshot->currentVersion);
        self::assertSame('main.portal', $snapshot->logicalReference->scope);
        self::assertSame($reference->stableId, $snapshot->logicalReference->stableId);
        self::assertNotNull($snapshot->latestVersion);
        self::assertSame(ObjectStorageOperationState::Committed, $snapshot->latestVersion->operationState);
        self::assertNotNull($snapshot->latestVersion->fileName);
        self::assertSame('invoice.pdf', $snapshot->latestVersion->fileName->value);
        self::assertSame('version:01JSTORAGE', $snapshot->latestVersion->versionReference);
        self::assertSame('evidence:01JSTORAGE', $snapshot->latestVersion->evidenceReference);
        self::assertSame('scan:01JSTORAGE', $snapshot->latestVersion->scanEvidenceReference);
        self::assertSame('scanner:test-qualified', $snapshot->latestVersion->scannerReference);
        self::assertSame('scanner-version:test-1', $snapshot->latestVersion->scannerVersion);
        self::assertSame('invoice.pdf', $snapshot->latestVersion->actualFileName?->value);
        self::assertSame('application/pdf', $snapshot->latestVersion->actualMediaType);
        self::assertSame(1, $repository->appendVersion(
            $reference,
            $request,
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed, $reference, $operation,
                'version:01JSTORAGE', 'evidence:01JSTORAGE',
            ),
            $this->passedScan($request, ObjectStorageFileName::fromString('invoice.pdf'), 'scan:01JSTORAGE'),
            ObjectStorageFileName::fromString('invoice.pdf'),
            'application/pdf',
            $context, $actor, 'replay same operation',
        ));
        $search = new ObjectStorageMetadataSearch($repository, new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $matches = $search->byReferencePrefix('main.portal', 'object:', 'main', $context, $actor,
            'search protected object metadata');
        self::assertCount(1, $matches);
        self::assertSame($object->value, $matches[0]->id->value);
        $deniedSearch = new ObjectStorageMetadataSearch($repository, new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void
            {
                throw new InvalidArgumentException('metadata search denied');
            }
        });
        self::assertSame([], $deniedSearch->byReferencePrefix('main.portal', 'object:', 'main', $context, $actor,
            'search denied object metadata'));
        self::assertSame([], $search->byReferencePrefix('main.portal', 'object:', 'main',
            CanonicalIdentifier::generate(), $actor, 'search another context metadata'));
        $candidateDeniedSearch = new ObjectStorageMetadataSearch($repository, new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void
            {
                if ($request->reference->stableId !== 'object:') {
                    throw new InvalidArgumentException('candidate search denied');
                }
            }
        });
        self::assertSame([], $candidateDeniedSearch->byReferencePrefix('main.portal', 'object:', 'main',
            $context, $actor, 'search candidate denied metadata'));
        self::assertCount(1, $history);
        self::assertSame(128, $history[0]->contentLength);
        self::assertSame('evidence:01JSTORAGE', $history[0]->evidenceReference);
        self::assertSame('scan:01JSTORAGE', $history[0]->scanEvidenceReference);
    }

    public function test_metadata_inspection_requires_authorization_before_database_access(): void
    {
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void
            {
                throw new InvalidArgumentException('inspection denied');
            }
        });

        $this->expectExceptionMessage('inspection denied');

        $repository->inspect(
            ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST'),
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'inspect protected metadata',
        );
    }

    public function test_metadata_inspection_rejects_control_characters_in_reason(): void
    {
        $authorizationCalls = 0;
        $repository = new DatabaseObjectStorageMetadataRepository(new class($authorizationCalls) implements ObjectStorageAccessAuthorizer
        {
            public function __construct(private int &$authorizationCalls) {}

            public function authorize(ObjectStorageAccessRequest $request): void
            {
                $this->authorizationCalls++;
            }
        });

        foreach (["read\nforged-entry", "read\rforged-entry", "read\0forged-entry", "read\x01forged-entry", "read\x7Fforged-entry"] as $reason) {
            try {
                $repository->inspect(
                    ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST'),
                    CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $reason,
                );
                self::fail('A control character was accepted in a metadata reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage operation reason unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, $authorizationCalls);
    }

    public function test_metadata_search_rejects_control_characters_before_authorization(): void
    {
        $authorizationCalls = 0;
        $access = new class($authorizationCalls) implements ObjectStorageAccessAuthorizer
        {
            public function __construct(private int &$authorizationCalls) {}

            public function authorize(ObjectStorageAccessRequest $request): void
            {
                $this->authorizationCalls++;
            }
        };
        $repository = new DatabaseObjectStorageMetadataRepository($access);
        $search = new ObjectStorageMetadataSearch($repository, $access);

        foreach (["search\nforged-entry", "search\rforged-entry", "search\0forged-entry", "search\x01forged-entry", "search\x7Fforged-entry"] as $reason) {
            try {
                $search->byReferencePrefix(
                    'main.portal', 'object:', 'main', CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(), $reason,
                );
                self::fail('A control character was accepted in a metadata search reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage metadata search is unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, $authorizationCalls);
    }

    public function test_metadata_search_rechecks_authority_after_inspection_before_returning_snapshot(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:search-revoked');
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $repository->registerObject(
            $reference, ObjectStorageObjectKind::Original, 'main', $context, $actor,
            'register search revocation fixture',
        );
        $searchAccess = new class implements ObjectStorageAccessAuthorizer
        {
            private int $calls = 0;

            public function authorize(ObjectStorageAccessRequest $request): void
            {
                SecurityChangeFence::assertHeld();
                $this->calls++;
                if ($this->calls === 3) {
                    throw new InvalidArgumentException('search authority revoked');
                }
            }
        };
        $search = new ObjectStorageMetadataSearch($repository, $searchAccess);

        self::assertSame([], $search->byReferencePrefix(
            'main.portal', 'object:search-', 'main', $context, $actor,
            'search object metadata with revoked access',
        ));
    }

    public function test_metadata_search_limit_counts_only_authorized_results(): void
    {
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        foreach (['object:search-a', 'object:search-b', 'object:search-c'] as $stableId) {
            $repository->registerObject(
                ObjectStorageReference::fromStrings('main.portal', $stableId),
                ObjectStorageObjectKind::Original, 'main', $context, $actor,
                'register metadata search limit fixture',
            );
        }

        $search = static function (array $eligible) use ($repository, $context, $actor): ObjectStorageMetadataSearch {
            $access = new class($eligible) implements ObjectStorageAccessAuthorizer
            {
                /** @param list<string> $eligible */
                public function __construct(private array $eligible) {}

                public function authorize(ObjectStorageAccessRequest $request): void
                {
                    if ($request->reference->stableId === 'object:search-'
                        || in_array($request->reference->stableId, $this->eligible, true)) {
                        return;
                    }

                    throw new InvalidArgumentException('metadata candidate is not visible');
                }
            };

            return new ObjectStorageMetadataSearch($repository, $access);
        };

        // More raw candidates than the requested limit must not disclose that
        // hidden objects exist or force a narrower-prefix response.
        $visible = $search(['object:search-b'])->byReferencePrefix(
            'main.portal', 'object:search-', 'main', $context, $actor,
            'search visible object metadata', 1,
        );
        self::assertCount(1, $visible);
        self::assertSame('object:search-b', $visible[0]->logicalReference->stableId);

        // The limit still applies once the caller can actually see too many
        // results, even when the excess candidate appears after hidden rows.
        $this->expectExceptionMessage('Object storage metadata search requires a narrower prefix.');
        $search(['object:search-a', 'object:search-c'])->byReferencePrefix(
            'main.portal', 'object:search-', 'main', $context, $actor,
            'search too many visible object metadata results', 1,
        );
    }

    public function test_metadata_search_continues_past_hidden_candidates_across_pages(): void
    {
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        for ($index = 0; $index < 101; $index++) {
            $repository->registerObject(
                ObjectStorageReference::fromStrings('main.portal', sprintf('object:page-%03d', $index)),
                ObjectStorageObjectKind::Original, 'main', $context, $actor,
                'register paged metadata search fixture',
            );
        }
        $visibleReference = 'object:page-101';
        $repository->registerObject(
            ObjectStorageReference::fromStrings('main.portal', $visibleReference),
            ObjectStorageObjectKind::Original, 'main', $context, $actor,
            'register visible paged metadata search fixture',
        );
        $access = new class($visibleReference) implements ObjectStorageAccessAuthorizer
        {
            public function __construct(private string $visibleReference) {}

            public function authorize(ObjectStorageAccessRequest $request): void
            {
                if ($request->reference->stableId === 'object:page-'
                    || $request->reference->stableId === $this->visibleReference) {
                    return;
                }

                throw new InvalidArgumentException('metadata candidate is not visible');
            }
        };
        $search = new ObjectStorageMetadataSearch($repository, $access);

        $matches = $search->byReferencePrefix(
            'main.portal', 'object:page-', 'main', $context, $actor,
            'search visible object after hidden page', 1,
        );

        self::assertCount(1, $matches);
        self::assertSame($visibleReference, $matches[0]->reference->stableId);
    }

    public function test_reusing_an_operation_identity_for_changed_content_is_rejected(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:operation-conflict');
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $repository->registerObject(
            $reference, ObjectStorageObjectKind::Original, 'main', $context, $actor,
            'register operation conflict test',
        );
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, 12, str_repeat('a', 64), 'object.v1', false,
        );
        $operation = new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed, $reference, $request->operationId,
            'version:operation-conflict', 'evidence:operation-conflict',
        );
        $scan = $this->passedScan($request, null, 'scan:operation-conflict');
        $repository->appendVersion(
            $reference, $request, $operation, $scan, null, 'application/pdf', $context, $actor, 'persist first operation',
        );
        $changedRequest = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, 13, str_repeat('b', 64), 'object.v1', false,
            operationId: $request->operationId,
        );
        $changedOperation = new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed, $reference, $request->operationId,
            'version:operation-conflict', 'evidence:operation-conflict',
        );

        $this->expectExceptionMessage('operation identity conflicts with persisted evidence');
        $repository->appendVersion(
            $reference, $changedRequest, $changedOperation,
            $this->passedScan($changedRequest, null, 'scan:operation-conflict-replay'), null, 'application/pdf',
            $context, $actor, 'reject changed operation replay',
        );
    }

    public function test_metadata_history_requires_authorization_before_database_access(): void
    {
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void
            {
                throw new InvalidArgumentException('history denied');
            }
        });

        $this->expectExceptionMessage('history denied');

        $repository->history(
            ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST'),
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'inspect protected history',
        );
    }

    public function test_version_persistence_rejects_operation_evidence_for_another_object(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST');
        $otherReference = ObjectStorageReference::fromStrings('main.portal', 'object:01JOTHER');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('operation reference mismatch');

        $repository->appendVersion(
            $reference,
            new ObjectStoragePutRequest(
                $reference,
                ObjectStorageObjectKind::Original,
                12,
                str_repeat('a', 64),
                'object.v1',
                true,
                'key:object-01',
            ),
            new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $otherReference, CanonicalIdentifier::generate()),
            new ObjectStorageContentScanResult(ObjectStorageContentScanState::Passed, 'scan:01JTEST', 'clean',
                scannerReference: 'scanner:synthetic', scannerVersion: 'v1'),
            null,
            'application/pdf',
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'append bound version',
        );
    }

    public function test_version_persistence_rejects_uncertain_provider_outcomes(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JUNCERTAIN');
        $context = CanonicalIdentifier::generate();
        $this->insertObject($reference, $context, 'original');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('Object storage version requires a committed operation.');

        $repository->appendVersion(
            $reference,
            $this->putRequest($reference, ObjectStorageObjectKind::Original),
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Uncertain, $reference, CanonicalIdentifier::generate(),
            ),
            new ObjectStorageContentScanResult(ObjectStorageContentScanState::Passed, 'scan:01JUNCERTAIN', 'clean',
                scannerReference: 'scanner:synthetic', scannerVersion: 'v1'),
            null,
            'application/pdf',
            $context,
            CanonicalIdentifier::generate(),
            'reject uncertain storage outcome',
        );
    }

    public function test_version_persistence_rejects_quarantined_content(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JQUARANTINE');
        $context = CanonicalIdentifier::generate();
        $this->insertObject($reference, $context, 'original');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('Object storage version requires passed content validation.');

        $repository->appendVersion(
            $reference,
            $this->putRequest($reference, ObjectStorageObjectKind::Original),
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate(),
            ),
            new ObjectStorageContentScanResult(
                ObjectStorageContentScanState::Quarantined, 'scan:01JQUARANTINE', 'malware_suspected',
            ),
            null,
            'application/pdf',
            $context,
            CanonicalIdentifier::generate(),
            'keep quarantined content out of accessible versions',
        );
    }

    public function test_scanner_provenance_reference_and_version_must_be_persisted_together(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:scanner-provenance-shape');
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original');
        $this->insertVersion($object, CanonicalIdentifier::generate(), 'committed');

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('object_storage_versions')->where('object_id', $object->value)->update([
            'scanner_reference' => 'scanner:test-qualified',
        ]);
    }

    public function test_scanner_observed_filename_cannot_become_a_storage_path(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:scanner-observation-shape');
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original');
        $this->insertVersion($object, CanonicalIdentifier::generate(), 'committed');

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('object_storage_versions')->where('object_id', $object->value)->update([
            'actual_file_name' => '../unsafe.pdf',
        ]);
    }

    public function test_copy_like_storage_placements_require_logical_lineage(): void
    {
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('logical lineage is required');

        $repository->registerObject(
            ObjectStorageReference::fromStrings('main.portal', 'archive:01JTEST'),
            ObjectStorageObjectKind::Archive,
            'main',
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'reject unbound archive placement',
        );
    }

    public function test_version_persistence_is_context_scoped_and_kind_bound(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST');
        $targetContext = CanonicalIdentifier::generate();
        $otherContext = CanonicalIdentifier::generate();
        $this->insertObject($reference, $targetContext, 'original');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $request = $this->putRequest($reference, ObjectStorageObjectKind::Original);
        $this->expectExceptionMessage('Object storage metadata is unavailable.');

        $repository->appendVersion(
            $reference,
            $request,
            new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $reference, $request->operationId),
            $this->passedScan($request, null, 'scan:01JTEST'),
            null,
            'application/pdf',
            $otherContext,
            CanonicalIdentifier::generate(),
            'reject wrong context',
        );
    }

    public function test_version_persistence_rejects_a_kind_change_for_an_existing_object(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST');
        $context = CanonicalIdentifier::generate();
        $this->insertObject($reference, $context, 'original');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $request = $this->putRequest($reference, ObjectStorageObjectKind::Archive);
        $this->expectExceptionMessage('Object storage object kind mismatch.');

        $repository->appendVersion(
            $reference,
            $request,
            new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $reference, $request->operationId),
            $this->passedScan($request, null, 'scan:01JTEST'),
            null,
            'application/pdf',
            $context,
            CanonicalIdentifier::generate(),
            'reject kind change',
        );
    }

    public function test_version_persistence_rejects_scan_evidence_bound_to_another_media_type(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:scan-media-binding');
        $context = CanonicalIdentifier::generate();
        $this->insertObject($reference, $context, 'original');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $request = $this->putRequest($reference, ObjectStorageObjectKind::Original);
        $operation = new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed, $reference, $request->operationId,
        );

        $this->expectExceptionMessage('Object storage scan evidence does not match the write request.');
        $repository->appendVersion(
            $reference,
            $request,
            $operation,
            $this->passedScan($request, null, 'scan:wrong-media', 'image/png'),
            null,
            'application/pdf',
            $context,
            CanonicalIdentifier::generate(),
            'reject scan evidence for another media type',
        );
    }

    public function test_history_rejects_control_characters_in_persisted_inspector_media_type(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:stored-media-control');
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $request = $this->putRequest($reference, ObjectStorageObjectKind::Original);
        $repository->appendVersion(
            $reference,
            $request,
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed, $reference, $request->operationId,
                'provider-version:stored-media-control', 'provider-evidence:stored-media-control',
            ),
            $this->passedScan($request, ObjectStorageFileName::fromString('report.pdf'), 'scan:stored-media-control'),
            ObjectStorageFileName::fromString('report.pdf'), 'application/pdf', $context, $actor,
            'store valid media type before corruption fixture',
        );
        DB::table('object_storage_versions')->where('operation_id', $request->operationId->value)
            ->update(['actual_media_type' => "application/pdf\t"]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Object storage metadata version is unavailable.');
        $repository->history($reference, $context, $actor, 'reject unsafe persisted media type');
    }

    public function test_history_fails_closed_when_the_current_version_ledger_is_inconsistent(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST');
        $context = CanonicalIdentifier::generate();
        $this->insertObject($reference, $context, 'original', 1);
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('version history integrity unavailable');

        $repository->history(
            $reference,
            $context,
            CanonicalIdentifier::generate(),
            'reject inconsistent version ledger',
        );
    }

    public function test_reconciliation_appends_evidence_and_snapshot_uses_latest_outcome(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST');
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original', 1);
        $operation = CanonicalIdentifier::generate();
        $this->insertVersion($object, $operation, 'uncertain');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $repository->reconcileVersion(
            $reference,
            1,
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed,
                $reference,
                $operation,
                'provider-version:01JTEST',
                'provider-evidence:01JTEST',
            ),
            $context,
            CanonicalIdentifier::generate(),
            'record reconciled provider outcome',
        );

        $snapshot = $repository->inspect(
            $reference,
            $context,
            CanonicalIdentifier::generate(),
            'inspect reconciled object',
        );

        self::assertNotNull($snapshot->latestVersion);
        self::assertSame(ObjectStorageOperationState::Committed, $snapshot->latestVersion->operationState);
        self::assertSame('provider-version:01JTEST', $snapshot->latestVersion->versionReference);
        self::assertSame('provider-evidence:01JTEST', $snapshot->latestVersion->evidenceReference);
    }

    public function test_uncertain_write_is_reserved_before_dispatch_and_blocks_another_version_until_reconciled(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:journaled-recovery');
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->insertObject($reference, $context, 'original');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $request = $this->putRequest($reference, ObjectStorageObjectKind::Original);
        $fileName = ObjectStorageFileName::fromString('journaled.pdf');
        $scan = $this->passedScan($request, $fileName, 'scan:journaled');

        self::assertSame(1, $repository->reserveUncertainVersion(
            $reference, $request, $scan, $fileName, 'application/pdf',
            $context, $actor, 'reserve provider write before dispatch',
        ));
        self::assertSame(1, $repository->reserveUncertainVersion(
            $reference, $request, $scan, $fileName, 'application/pdf',
            $context, $actor, 'retry same provider reservation',
        ));
        $snapshot = $repository->inspect($reference, $context, $actor, 'inspect pending write journal');
        self::assertSame(ObjectStorageOperationState::Uncertain, $snapshot->latestVersion?->operationState);
        self::assertSame('scan:journaled', $snapshot->latestVersion?->scanEvidenceReference);
        self::assertSame('scanner:test-qualified', $snapshot->latestVersion?->scannerReference);
        self::assertSame('scanner-version:test-1', $snapshot->latestVersion?->scannerVersion);
        self::assertSame('journaled.pdf', $snapshot->latestVersion?->actualFileName?->value);
        self::assertSame('application/pdf', $snapshot->latestVersion?->actualMediaType);

        try {
            $nextRequest = $this->putRequest($reference, ObjectStorageObjectKind::Original);
            $repository->reserveUncertainVersion(
                $reference, $nextRequest,
                $this->passedScan($nextRequest, null, 'scan:next-request'), null,
                'application/pdf', $context, $actor, 'reject concurrent next version',
            );
            self::fail('A new object version bypassed an unresolved provider write.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage has an unresolved write requiring reconciliation.', $exception->getMessage());
        }

        $committed = new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $reference,
            $request->operationId, 'provider-version:journaled', 'provider-evidence:journaled');
        $repository->reconcileVersion($reference, 1, $committed, $context, $actor,
            'reconcile journaled provider write');
        self::assertSame(ObjectStorageOperationState::Committed,
            $repository->inspect($reference, $context, $actor, 'inspect reconciled journal')->latestVersion?->operationState);
    }

    public function test_unavailable_reconciliation_remains_recoverable_until_a_definite_outcome(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:unavailable-then-committed');
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original', 1);
        $operation = CanonicalIdentifier::generate();
        $this->insertVersion($object, $operation, 'uncertain');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });
        $unavailable = new ObjectStorageOperationResult(ObjectStorageOperationState::Unavailable, $reference, $operation);
        $repository->reconcileVersion($reference, 1, $unavailable, $context, CanonicalIdentifier::generate(),
            'record unavailable recovery lookup');
        $committed = new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $reference, $operation,
            'provider-version:later', 'provider-evidence:later');

        $repository->reconcileVersion($reference, 1, $committed, $context, CanonicalIdentifier::generate(),
            'record later definite recovery outcome');

        self::assertSame(ObjectStorageOperationState::Committed,
            $repository->inspect($reference, $context, CanonicalIdentifier::generate(), 'inspect recovered write')->latestVersion?->operationState);
    }

    public function test_reconciliation_cannot_rewrite_a_terminal_outcome(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST');
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original', 1);
        $operation = CanonicalIdentifier::generate();
        $this->insertVersion($object, $operation, 'committed');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('terminal outcome cannot be rewritten');

        $repository->reconcileVersion(
            $reference,
            1,
            new ObjectStorageOperationResult(ObjectStorageOperationState::Rejected, $reference, $operation),
            $context,
            CanonicalIdentifier::generate(),
            'reject terminal rewrite',
        );
    }

    public function test_reconciliation_cannot_replace_evidence_for_the_same_terminal_outcome(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:terminal-evidence-binding');
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original', 1);
        $operation = CanonicalIdentifier::generate();
        $this->insertVersion($object, $operation, 'committed');
        DB::table('object_storage_versions')->where('operation_id', $operation->value)->update([
            'version_reference' => 'provider-version:terminal',
            'evidence_reference' => 'provider-evidence:original',
        ]);
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('terminal outcome cannot be rewritten');

        $repository->reconcileVersion(
            $reference,
            1,
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed,
                $reference,
                $operation,
                'provider-version:terminal',
                'provider-evidence:replacement',
            ),
            $context,
            CanonicalIdentifier::generate(),
            'reject replacement terminal evidence',
        );
    }

    public function test_reconciliation_requires_the_exact_operation_identity(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST');
        $context = CanonicalIdentifier::generate();
        $object = $this->insertObject($reference, $context, 'original', 1);
        $this->insertVersion($object, CanonicalIdentifier::generate(), 'uncertain');
        $repository = new DatabaseObjectStorageMetadataRepository(new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        });

        $this->expectExceptionMessage('operation identity unavailable');

        $repository->reconcileVersion(
            $reference,
            1,
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed,
                $reference,
                CanonicalIdentifier::generate(),
            ),
            $context,
            CanonicalIdentifier::generate(),
            'reject wrong operation identity',
        );
    }

    public function test_metadata_snapshot_is_explicitly_non_serving(): void
    {
        $snapshot = new ObjectStorageMetadataSnapshot(
            CanonicalIdentifier::generate(),
            ObjectStorageReference::fromStrings('main.portal', 'object:01JTEST'),
            ObjectStorageLogicalReference::fromStrings('main.portal', 'logical:01JTEST'),
            ObjectStorageObjectKind::Original,
            'main',
            CanonicalIdentifier::generate(),
            1,
            new ObjectStorageMetadataVersion(
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
                1,
                null,
                12,
                str_repeat('a', 64),
                'object.v1',
                true,
                'key:object-01',
                ObjectStorageOperationState::Committed,
                ObjectStorageContentScanState::Passed,
                'version:01JTEST',
                'evidence:01JTEST',
                'scan:01JTEST',
                'scanner:synthetic',
                'v1',
            ),
        );

        self::assertSame('main.portal', $snapshot->reference->scope);
        self::assertNotNull($snapshot->latestVersion);
        self::assertSame(1, $snapshot->latestVersion->number);
        self::assertArrayNotHasKey('physicalLocator', get_object_vars($snapshot));
        self::assertArrayNotHasKey('payload', get_object_vars($snapshot->latestVersion));
    }

    private function insertObject(
        ObjectStorageReference $reference,
        CanonicalIdentifier $context,
        string $kind,
        int $currentVersion = 0,
    ): CanonicalIdentifier {
        $id = CanonicalIdentifier::generate();
        $now = now();
        DB::table('object_storage_objects')->insert([
            'id' => $id->value,
            'scope' => $reference->scope,
            'stable_reference' => $reference->stableId,
            'kind' => $kind,
            'context_kind' => 'main',
            'context_id' => $context->value,
            'current_version' => $currentVersion,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    private function insertVersion(
        CanonicalIdentifier $object,
        CanonicalIdentifier $operation,
        string $state,
    ): void {
        DB::table('object_storage_versions')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'operation_id' => $operation->value,
            'object_id' => $object->value,
            'version' => 1,
            'file_name' => null,
            'content_length' => 12,
            'sha256' => str_repeat('a', 64),
            'format_version' => 'object.v1',
            'encrypted' => false,
            'encryption_key_reference' => null,
            'operation_state' => $state,
            'scan_state' => 'passed',
            'version_reference' => null,
            'evidence_reference' => 'scan:01JTEST',
            'created_at' => now(),
        ]);
    }

    private function putRequest(ObjectStorageReference $reference, ObjectStorageObjectKind $kind): ObjectStoragePutRequest
    {
        return new ObjectStoragePutRequest(
            $reference,
            $kind,
            12,
            str_repeat('a', 64),
            'object.v1',
            true,
            'key:object-01',
        );
    }

    private function passedScan(
        ObjectStoragePutRequest $request,
        ?ObjectStorageFileName $fileName,
        string $evidence,
        string $declaredMediaType = 'application/pdf',
    ): ObjectStorageContentScanResult {
        return ObjectStorageContentScanResult::forRequest(
            ObjectStorageContentScanState::Passed,
            $evidence,
            'clean',
            $request->reference,
            $fileName,
            $declaredMediaType,
            $request->contentLength,
            $request->sha256,
            'scanner:test-qualified',
            'scanner-version:test-1',
            $fileName?->value,
            $declaredMediaType,
        );
    }
}
