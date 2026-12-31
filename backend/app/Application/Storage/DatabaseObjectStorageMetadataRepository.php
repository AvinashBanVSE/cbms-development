<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Durable provider-neutral metadata persistence. The access authorizer is
 * checked before every write; the default composition remains fail-closed.
 */
final readonly class DatabaseObjectStorageMetadataRepository implements ObjectStorageWriteJournal
{
    public function __construct(private ObjectStorageAccessAuthorizer $access) {}

    public function reconcileVersion(
        ObjectStorageReference $reference,
        int $version,
        ObjectStorageOperationResult $result,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        if ($version < 1) {
            throw new InvalidArgumentException('Object storage version unavailable.');
        }
        if ($result->reference->key() !== $reference->key()) {
            throw new InvalidArgumentException('Object storage operation reference mismatch.');
        }
        $this->assertReason($reason);

        DB::transaction(function () use ($reference, $version, $result, $context, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $this->access->authorize(new ObjectStorageAccessRequest(
                $reference, $actor, $context, 'storage.metadata.reconcile'));
            /** @var object{id:string}|null $object */
            $object = DB::table('object_storage_objects')
                ->where('scope', $reference->scope)
                ->where('stable_reference', $reference->stableId)
                ->where('context_id', $context->value)
                ->lockForUpdate()
                ->first(['id']);
            if ($object === null) {
                throw new InvalidArgumentException('Object storage metadata is unavailable.');
            }

            $storedVersion = DB::table('object_storage_versions')
                ->where('object_id', DatabaseRow::string($object, 'id'))
                ->where('version', $version)
                ->lockForUpdate()
                ->first(['id', 'operation_id', 'operation_state', 'version_reference', 'evidence_reference']);
            if ($storedVersion === null || DatabaseRow::nullableString($storedVersion, 'operation_id') === null
                || DatabaseRow::nullableString($storedVersion, 'operation_id') !== $result->operationId->value) {
                throw new InvalidArgumentException('Object storage operation identity unavailable.');
            }

            $storedVersionId = DatabaseRow::string($storedVersion, 'id');
            $latest = $this->latestReconciliation($storedVersionId);
            $currentState = $latest === null
                ? DatabaseRow::string($storedVersion, 'operation_state')
                : DatabaseRow::string($latest, 'operation_state');
            if (! in_array($currentState, [ObjectStorageOperationState::Uncertain->value,
                ObjectStorageOperationState::Unavailable->value], true)) {
                $currentVersionReference = $latest === null
                    ? DatabaseRow::nullableString($storedVersion, 'version_reference')
                    : DatabaseRow::nullableString($latest, 'version_reference');
                $currentEvidenceReference = $latest === null
                    ? DatabaseRow::nullableString($storedVersion, 'evidence_reference')
                    : DatabaseRow::nullableString($latest, 'evidence_reference');
                if ($currentState !== $result->state->value
                    || $currentVersionReference !== $result->versionReference
                    || $currentEvidenceReference !== $result->evidenceReference) {
                    throw new InvalidArgumentException('Object storage terminal outcome cannot be rewritten.');
                }
            }

            DB::table('object_storage_operation_reconciliations')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'version_id' => $storedVersionId,
                'operation_id' => $result->operationId->value,
                'operation_state' => $result->state->value,
                'version_reference' => $result->versionReference,
                'evidence_reference' => $result->evidenceReference,
                'actor_id' => $actor->value,
                'context_id' => $context->value,
                'reason' => $reason,
                'created_at' => now(),
            ]);
        }, 3);
    }

    /** @return list<ObjectStorageMetadataVersion> */
    public function history(
        ObjectStorageReference $reference,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        $this->assertReason($reason);

        return DB::transaction(function () use ($reference, $context, $actor): array {
            SecurityChangeFence::acquire();
            $this->access->authorize(new ObjectStorageAccessRequest(
                $reference, $actor, $context, 'storage.metadata.history'));
            $object = DB::table('object_storage_objects')
                ->where('scope', $reference->scope)
                ->where('stable_reference', $reference->stableId)
                ->where('context_id', $context->value)
                ->first(['id', 'current_version']);
            if ($object === null) {
                throw new InvalidArgumentException('Object storage metadata is unavailable.');
            }

            $versions = DB::table('object_storage_versions')
                ->where('object_id', DatabaseRow::string($object, 'id'))
                ->orderBy('version')
                ->get()
                ->all();

            $currentVersion = DatabaseRow::integer($object, 'current_version');
            $latestVersion = $versions === [] ? 0 : DatabaseRow::integer($versions[count($versions) - 1], 'version');
            if ($latestVersion !== $currentVersion) {
                throw new InvalidArgumentException('Object storage version history integrity unavailable.');
            }

            return array_values(array_map(
                fn (object $version): ObjectStorageMetadataVersion => $this->versionSnapshot(
                    $version, $this->latestReconciliation(DatabaseRow::string($version, 'id'))),
                $versions,
            ));
        }, 3);
    }

    public function inspect(
        ObjectStorageReference $reference,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): ObjectStorageMetadataSnapshot {
        $this->assertReason($reason);

        return DB::transaction(function () use ($reference, $context, $actor): ObjectStorageMetadataSnapshot {
            SecurityChangeFence::acquire();
            $this->access->authorize(new ObjectStorageAccessRequest(
                $reference, $actor, $context, 'storage.metadata.inspect'));
            $object = DB::table('object_storage_objects')
                ->where('scope', $reference->scope)
                ->where('stable_reference', $reference->stableId)
                ->where('context_id', $context->value)
                ->first();
            if ($object === null) {
                throw new InvalidArgumentException('Object storage metadata is unavailable.');
            }
            $logicalScope = DatabaseRow::nullableString($object, 'logical_scope');
            $logicalReference = DatabaseRow::nullableString($object, 'logical_reference');
            if (($logicalScope === null || $logicalReference === null)
                && DatabaseRow::string($object, 'kind') === ObjectStorageObjectKind::Original->value) {
                $logicalScope = DatabaseRow::string($object, 'scope');
                $logicalReference = DatabaseRow::string($object, 'stable_reference');
            }
            if ($logicalScope === null || $logicalReference === null) {
                throw new InvalidArgumentException('Object storage logical attribution unavailable.');
            }

            $version = DB::table('object_storage_versions')
                ->where('object_id', DatabaseRow::string($object, 'id'))
                ->where('version', DatabaseRow::integer($object, 'current_version'))
                ->first();
            if (DatabaseRow::integer($object, 'current_version') > 0 && $version === null) {
                throw new InvalidArgumentException('Object storage current version integrity unavailable.');
            }

            return new ObjectStorageMetadataSnapshot(
                CanonicalIdentifier::fromString(DatabaseRow::string($object, 'id')),
                ObjectStorageReference::fromStrings(DatabaseRow::string($object, 'scope'), DatabaseRow::string($object, 'stable_reference')),
                ObjectStorageLogicalReference::fromStrings($logicalScope, $logicalReference),
                ObjectStorageObjectKind::from(DatabaseRow::string($object, 'kind')),
                DatabaseRow::string($object, 'context_kind'),
                CanonicalIdentifier::fromString(DatabaseRow::string($object, 'context_id')),
                DatabaseRow::integer($object, 'current_version'),
                $version === null ? null : $this->versionSnapshot($version, $this->latestReconciliation(DatabaseRow::string($version, 'id'))),
            );
        }, 3);
    }

    public function registerObject(
        ObjectStorageReference $reference,
        ObjectStorageObjectKind $kind,
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
        ?ObjectStorageLogicalReference $logicalReference = null,
    ): CanonicalIdentifier {
        $this->assertContext($contextKind);
        $this->assertReason($reason);
        if ($logicalReference === null && in_array($kind, [
            ObjectStorageObjectKind::Replica,
            ObjectStorageObjectKind::Archive,
            ObjectStorageObjectKind::Migrated,
        ], true)) {
            throw new InvalidArgumentException('Object storage logical lineage is required for this placement.');
        }
        $logicalReference ??= ObjectStorageLogicalReference::fromReference($reference);

        return DB::transaction(function () use (
            $reference, $logicalReference, $kind, $contextKind, $context, $actor,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->access->authorize(new ObjectStorageAccessRequest(
                $reference, $actor, $context, 'storage.metadata.register'));
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['object-storage:'.$reference->key()]);
            if (DB::table('object_storage_objects')->where('scope', $reference->scope)
                ->where('stable_reference', $reference->stableId)->exists()) {
                throw new InvalidArgumentException('Object storage metadata already exists.');
            }
            $id = CanonicalIdentifier::generate();
            DB::table('object_storage_objects')->insert([
                'id' => $id->value,
                'scope' => $reference->scope,
                'stable_reference' => $reference->stableId,
                'logical_scope' => $logicalReference->scope,
                'logical_reference' => $logicalReference->stableId,
                'kind' => $kind->value,
                'context_kind' => $contextKind,
                'context_id' => $context->value,
                'current_version' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    public function appendVersion(
        ObjectStorageReference $reference,
        ObjectStoragePutRequest $request,
        ObjectStorageOperationResult $operation,
        ObjectStorageContentScanResult $scan,
        ?ObjectStorageFileName $fileName,
        string $declaredMediaType,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        if ($request->reference->key() !== $reference->key()) {
            throw new InvalidArgumentException('Object storage version reference mismatch.');
        }
        if ($operation->reference->key() !== $reference->key()) {
            throw new InvalidArgumentException('Object storage operation reference mismatch.');
        }
        $this->assertReason($reason);

        // Only a confirmed provider write with a clean scan may enter the
        // ordinary version catalogue. Rejected, quarantined, unavailable, or
        // uncertain content must never become the object's current version.
        if ($operation->state !== ObjectStorageOperationState::Committed) {
            throw new InvalidArgumentException('Object storage version requires a committed operation.');
        }
        if ($scan->state !== ObjectStorageContentScanState::Passed) {
            throw new InvalidArgumentException('Object storage version requires passed content validation.');
        }
        if (! $scan->matchesRequest($reference, $fileName, $declaredMediaType,
            $request->contentLength, $request->sha256)) {
            throw new InvalidArgumentException('Object storage scan evidence does not match the write request.');
        }
        if ($operation->operationId->value !== $request->operationId->value) {
            throw new InvalidArgumentException('Object storage operation identity mismatch.');
        }

        return DB::transaction(function () use (
            $reference, $request, $operation, $scan, $fileName, $context, $actor,
        ): int {
            SecurityChangeFence::acquire();
            $this->access->authorize(new ObjectStorageAccessRequest(
                $reference, $actor, $context, 'storage.metadata.append_version'));
            $object = DB::table('object_storage_objects')->where('scope', $reference->scope)
                ->where('stable_reference', $reference->stableId)
                ->where('context_id', $context->value)
                ->lockForUpdate()->first();
            if ($object === null) {
                throw new InvalidArgumentException('Object storage metadata is unavailable.');
            }
            if (DatabaseRow::string($object, 'kind') !== $request->kind->value) {
                throw new InvalidArgumentException('Object storage object kind mismatch.');
            }
            $objectId = DatabaseRow::string($object, 'id');
            $existing = DB::table('object_storage_versions')
                ->where('operation_id', $operation->operationId->value)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                $expectedEvidence = $operation->evidenceReference ?? $scan->evidenceReference;
                if (DatabaseRow::string($existing, 'object_id') !== $objectId
                    || DatabaseRow::nullableString($existing, 'file_name') !== $fileName?->value
                    || DatabaseRow::integer($existing, 'content_length') !== $request->contentLength
                    || DatabaseRow::string($existing, 'sha256') !== $request->sha256
                    || DatabaseRow::string($existing, 'format_version') !== $request->formatVersion
                    || DatabaseRow::boolean($existing, 'encrypted') !== $request->encrypted
                    || DatabaseRow::nullableString($existing, 'encryption_key_reference') !== $request->encryptionKeyReference
                    || DatabaseRow::string($existing, 'operation_state') !== $operation->state->value
                    || DatabaseRow::string($existing, 'scan_state') !== $scan->state->value
                    || DatabaseRow::nullableString($existing, 'version_reference') !== $operation->versionReference
                    || DatabaseRow::nullableString($existing, 'evidence_reference') !== $expectedEvidence
                    || DatabaseRow::nullableString($existing, 'scan_evidence_reference') !== $scan->evidenceReference
                    || DatabaseRow::nullableString($existing, 'scanner_reference') !== $scan->scannerReference
                    || DatabaseRow::nullableString($existing, 'scanner_version') !== $scan->scannerVersion
                    || DatabaseRow::nullableString($existing, 'actual_file_name') !== $scan->actualFileName
                    || DatabaseRow::nullableString($existing, 'actual_media_type') !== $scan->actualMediaType) {
                    throw new InvalidArgumentException('Object storage operation identity conflicts with persisted evidence.');
                }

                return DatabaseRow::integer($existing, 'version');
            }
            $version = DatabaseRow::integer($object, 'current_version') + 1;
            $id = CanonicalIdentifier::generate();
            DB::table('object_storage_versions')->insert([
                'id' => $id->value,
                'operation_id' => $operation->operationId->value,
                'object_id' => DatabaseRow::string($object, 'id'),
                'version' => $version,
                'file_name' => $fileName?->value,
                'content_length' => $request->contentLength,
                'sha256' => $request->sha256,
                'format_version' => $request->formatVersion,
                'encrypted' => $request->encrypted,
                'encryption_key_reference' => $request->encryptionKeyReference,
                'operation_state' => $operation->state->value,
                'scan_state' => $scan->state->value,
                'version_reference' => $operation->versionReference,
                'evidence_reference' => $operation->evidenceReference ?? $scan->evidenceReference,
                'scan_evidence_reference' => $scan->evidenceReference,
                'scanner_reference' => $scan->scannerReference,
                'scanner_version' => $scan->scannerVersion,
                'actual_file_name' => $scan->actualFileName,
                'actual_media_type' => $scan->actualMediaType,
                'created_at' => now(),
            ]);
            DB::table('object_storage_objects')->where('id', DatabaseRow::string($object, 'id'))->update([
                'current_version' => $version,
                'updated_at' => now(),
            ]);

            return $version;
        }, 3);
    }

    public function reserveUncertainVersion(
        ObjectStorageReference $reference,
        ObjectStoragePutRequest $request,
        ObjectStorageContentScanResult $scan,
        ?ObjectStorageFileName $fileName,
        string $declaredMediaType,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        if ($request->reference->key() !== $reference->key()
            || $scan->state !== ObjectStorageContentScanState::Passed
            || ! $scan->matchesRequest($reference, $fileName, $declaredMediaType,
                $request->contentLength, $request->sha256)) {
            throw new InvalidArgumentException('Object storage write reservation binding unavailable.');
        }
        $this->assertReason($reason);

        return DB::transaction(function () use (
            $reference, $request, $scan, $fileName, $context, $actor,
        ): int {
            SecurityChangeFence::acquire();
            $this->access->authorize(new ObjectStorageAccessRequest(
                $reference, $actor, $context, 'storage.metadata.append_version'));
            $object = DB::table('object_storage_objects')->where('scope', $reference->scope)
                ->where('stable_reference', $reference->stableId)->where('context_id', $context->value)
                ->lockForUpdate()->first();
            if ($object === null || DatabaseRow::string($object, 'kind') !== $request->kind->value) {
                throw new InvalidArgumentException('Object storage metadata is unavailable.');
            }
            $objectId = DatabaseRow::string($object, 'id');
            $currentVersion = DatabaseRow::integer($object, 'current_version');
            $existing = DB::table('object_storage_versions')->where('operation_id', $request->operationId->value)
                ->lockForUpdate()->first();
            if ($existing !== null) {
                $existingId = DatabaseRow::string($existing, 'id');
                $existingState = $this->latestReconciliation($existingId);
                $existingState = $existingState === null ? DatabaseRow::string($existing, 'operation_state')
                    : DatabaseRow::string($existingState, 'operation_state');
                if (DatabaseRow::string($existing, 'object_id') !== $objectId
                    || DatabaseRow::integer($existing, 'version') !== $currentVersion
                    || DatabaseRow::nullableString($existing, 'file_name') !== $fileName?->value
                    || DatabaseRow::integer($existing, 'content_length') !== $request->contentLength
                    || DatabaseRow::string($existing, 'sha256') !== $request->sha256
                    || DatabaseRow::string($existing, 'format_version') !== $request->formatVersion
                    || DatabaseRow::boolean($existing, 'encrypted') !== $request->encrypted
                    || DatabaseRow::nullableString($existing, 'encryption_key_reference') !== $request->encryptionKeyReference
                    || DatabaseRow::string($existing, 'operation_state') !== ObjectStorageOperationState::Uncertain->value
                    || ! in_array($existingState, [ObjectStorageOperationState::Uncertain->value,
                        ObjectStorageOperationState::Unavailable->value], true)
                    || DatabaseRow::string($existing, 'scan_state') !== $scan->state->value
                    || DatabaseRow::nullableString($existing, 'scan_evidence_reference') !== $scan->evidenceReference
                    || DatabaseRow::nullableString($existing, 'scanner_reference') !== $scan->scannerReference
                    || DatabaseRow::nullableString($existing, 'scanner_version') !== $scan->scannerVersion
                    || DatabaseRow::nullableString($existing, 'actual_file_name') !== $scan->actualFileName
                    || DatabaseRow::nullableString($existing, 'actual_media_type') !== $scan->actualMediaType) {
                    throw new InvalidArgumentException('Object storage operation identity conflicts with persisted evidence.');
                }

                return DatabaseRow::integer($existing, 'version');
            }
            if ($currentVersion > 0) {
                $previous = DB::table('object_storage_versions')->where('object_id', $objectId)
                    ->where('version', $currentVersion)->lockForUpdate()->first(['id', 'operation_state']);
                if ($previous === null) {
                    throw new InvalidArgumentException('Object storage current version integrity unavailable.');
                }
                $latest = $this->latestReconciliation(DatabaseRow::string($previous, 'id'));
                $state = $latest === null ? DatabaseRow::string($previous, 'operation_state')
                    : DatabaseRow::string($latest, 'operation_state');
                if (in_array($state, [ObjectStorageOperationState::Uncertain->value,
                    ObjectStorageOperationState::Unavailable->value], true)) {
                    throw new InvalidArgumentException('Object storage has an unresolved write requiring reconciliation.');
                }
            }

            $version = $currentVersion + 1;
            DB::table('object_storage_versions')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'operation_id' => $request->operationId->value,
                'object_id' => $objectId,
                'version' => $version,
                'file_name' => $fileName?->value,
                'content_length' => $request->contentLength,
                'sha256' => $request->sha256,
                'format_version' => $request->formatVersion,
                'encrypted' => $request->encrypted,
                'encryption_key_reference' => $request->encryptionKeyReference,
                'operation_state' => ObjectStorageOperationState::Uncertain->value,
                'scan_state' => $scan->state->value,
                'version_reference' => null,
                'evidence_reference' => null,
                'scan_evidence_reference' => $scan->evidenceReference,
                'scanner_reference' => $scan->scannerReference,
                'scanner_version' => $scan->scannerVersion,
                'actual_file_name' => $scan->actualFileName,
                'actual_media_type' => $scan->actualMediaType,
                'created_at' => now(),
            ]);
            DB::table('object_storage_objects')->where('id', $objectId)->update([
                'current_version' => $version, 'updated_at' => now(),
            ]);

            return $version;
        }, 3);
    }

    private function assertContext(string $contextKind): void
    {
        if (! in_array($contextKind, ['main', 'provider', 'organization', 'unit'], true)) {
            throw new InvalidArgumentException('Object storage context unavailable.');
        }
    }

    private function assertReason(string $reason): void
    {
        if ($reason === '' || $reason !== trim($reason) || strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Object storage operation reason unavailable.');
        }
    }

    private function latestReconciliation(string $versionId): ?object
    {
        return DB::table('object_storage_operation_reconciliations')
            ->where('version_id', $versionId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first(['operation_state', 'version_reference', 'evidence_reference']);
    }

    private function versionSnapshot(object $version, ?object $reconciliation = null): ObjectStorageMetadataVersion
    {
        $operationId = DatabaseRow::nullableString($version, 'operation_id');
        $fileName = DatabaseRow::nullableString($version, 'file_name');
        $versionReference = $reconciliation === null
            ? DatabaseRow::nullableString($version, 'version_reference')
            : DatabaseRow::nullableString($reconciliation, 'version_reference');
        $evidenceReference = $reconciliation === null
            ? DatabaseRow::nullableString($version, 'evidence_reference')
            : DatabaseRow::nullableString($reconciliation, 'evidence_reference');

        return new ObjectStorageMetadataVersion(
            CanonicalIdentifier::fromString(DatabaseRow::string($version, 'id')),
            $operationId === null ? null : CanonicalIdentifier::fromString($operationId),
            DatabaseRow::integer($version, 'version'),
            $fileName === null ? null : ObjectStorageFileName::fromString($fileName),
            DatabaseRow::integer($version, 'content_length'),
            DatabaseRow::string($version, 'sha256'),
            DatabaseRow::string($version, 'format_version'),
            DatabaseRow::boolean($version, 'encrypted'),
            DatabaseRow::nullableString($version, 'encryption_key_reference'),
            ObjectStorageOperationState::from($reconciliation === null
                ? DatabaseRow::string($version, 'operation_state')
                : DatabaseRow::string($reconciliation, 'operation_state')),
            ObjectStorageContentScanState::from(DatabaseRow::string($version, 'scan_state')),
            $versionReference,
            $evidenceReference,
            DatabaseRow::nullableString($version, 'scan_evidence_reference'),
            DatabaseRow::nullableString($version, 'scanner_reference'),
            DatabaseRow::nullableString($version, 'scanner_version'),
            ($actualFileName = DatabaseRow::nullableString($version, 'actual_file_name')) === null
                ? null : ObjectStorageFileName::fromString($actualFileName),
            DatabaseRow::nullableString($version, 'actual_media_type'),
        );
    }
}
