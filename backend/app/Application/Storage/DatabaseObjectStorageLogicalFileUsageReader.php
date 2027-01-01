<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Counts current, committed and content-scanned logical file versions once
 * per logical identity. Physical replicas and historical versions therefore
 * cannot inflate the attributable file-byte total.
 *
 * This reader is intentionally not the production ObjectStorageUsageReader
 * binding: logical database-byte measurement remains unresolved, so callers
 * requiring the combined usage snapshot continue to fail closed.
 */
final readonly class DatabaseObjectStorageLogicalFileUsageReader implements ObjectStorageLogicalFileUsageReader
{
    public function __construct(
        private ObjectStorageUsageAccessAuthorizer $access,
        private ?ObjectStorageScannerQualificationReader $scannerQualifications = null,
    ) {}

    public function forContext(
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->assertContextKind($contextKind);
        $this->assertReason($reason);
        $this->access->authorize($contextKind, $context, $actor, $reason);

        /** @var list<object{id:string,current_version:int|string,logical_scope:?string,logical_reference:?string,version:int|string|null,content_length:int|string|null,operation_state:?string,scan_state:?string,scan_evidence_reference:?string,scanner_reference:?string,scanner_version:?string}> $rows */
        $rows = DB::table('object_storage_objects as objects')
            ->leftJoin('object_storage_versions as versions', function (JoinClause $join): void {
                $join->on('versions.object_id', '=', 'objects.id')
                    ->on('versions.version', '=', 'objects.current_version');
            })
            ->where('objects.context_id', $context->value)
            ->where('objects.context_kind', $contextKind)
            ->orderBy('objects.id')
            ->get([
                'objects.id',
                'objects.current_version',
                'objects.logical_scope',
                'objects.logical_reference',
                'versions.version',
                'versions.content_length',
                'versions.operation_state',
                'versions.scan_state',
                'versions.scan_evidence_reference',
                'versions.scanner_reference',
                'versions.scanner_version',
            ])
            ->all();

        /** @var array<string,int> $logicalBytes */
        $logicalBytes = [];
        $qualification = null;
        foreach ($rows as $row) {
            $currentVersion = $this->unsignedInteger($row->current_version, 'Object storage version ledger unavailable.');
            if ($currentVersion === 0) {
                continue;
            }

            if ($row->logical_scope === null || $row->logical_reference === null
                || $row->version === null || $row->content_length === null
                || $row->operation_state === null || $row->scan_state === null) {
                throw new InvalidArgumentException('Object storage logical file attribution unavailable.');
            }
            $storedVersion = $this->unsignedInteger($row->version, 'Object storage version ledger unavailable.');
            if ($storedVersion !== $currentVersion
                || $row->operation_state !== ObjectStorageOperationState::Committed->value
                || $row->scan_state !== ObjectStorageContentScanState::Passed->value
                || $row->scan_evidence_reference === null
                || $row->scanner_reference === null || $row->scanner_version === null) {
                throw new InvalidArgumentException('Object storage logical file evidence unavailable.');
            }

            if ($this->scannerQualifications === null) {
                throw new InvalidArgumentException('Object storage scanner qualification is unavailable.');
            }
            $qualification ??= $this->scannerQualifications->current();
            if ($qualification === null) {
                throw new InvalidArgumentException('Object storage scanner qualification is unavailable.');
            }
            if ($row->scanner_reference !== $qualification->reference
                || $row->scanner_version !== $qualification->version) {
                throw new InvalidArgumentException('Object storage scanner qualification is stale.');
            }

            $logicalReference = ObjectStorageLogicalReference::fromStrings(
                $row->logical_scope,
                $row->logical_reference,
            );
            $bytes = $this->unsignedInteger($row->content_length, 'Object storage logical file size unavailable.');
            $key = $logicalReference->key();
            if (isset($logicalBytes[$key]) && $logicalBytes[$key] !== $bytes) {
                throw new InvalidArgumentException('Object storage duplicate logical size conflict.');
            }
            $logicalBytes[$key] = $bytes;
        }

        $total = 0;
        foreach ($logicalBytes as $bytes) {
            if (PHP_INT_MAX - $total < $bytes) {
                throw new InvalidArgumentException('Object storage logical file usage exceeds the supported range.');
            }
            $total += $bytes;
        }

        // The query and aggregation can outlive a grant. Recheck current access
        // at the disclosure boundary before returning even an aggregate count.
        $this->access->authorize($contextKind, $context, $actor, $reason);
        if ($qualification !== null) {
            $current = $this->scannerQualifications?->current();
            if ($current === null || $current->reference !== $qualification->reference
                || $current->version !== $qualification->version) {
                throw new InvalidArgumentException('Object storage scanner qualification changed during measurement.');
            }
        }

        return $total;
    }

    private function assertReason(string $reason): void
    {
        if ($reason === '' || $reason !== trim($reason) || strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Object storage operation reason unavailable.');
        }
    }

    private function assertContextKind(string $contextKind): void
    {
        if (! in_array($contextKind, ['main', 'provider', 'organization', 'unit'], true)) {
            throw new InvalidArgumentException('Object storage usage context is unavailable.');
        }
    }

    private function unsignedInteger(int|string $value, string $message): int
    {
        $text = (string) $value;
        if ($text === '' || preg_match('/^\d+$/D', $text) !== 1
            || (strlen($text) > strlen((string) PHP_INT_MAX)
                || (strlen($text) === strlen((string) PHP_INT_MAX) && strcmp($text, (string) PHP_INT_MAX) > 0))) {
            throw new InvalidArgumentException($message);
        }

        return (int) $text;
    }
}
