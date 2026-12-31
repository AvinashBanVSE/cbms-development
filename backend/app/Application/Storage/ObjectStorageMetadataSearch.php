<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Bounded metadata-only search within one exact authorized context and storage scope. */
final readonly class ObjectStorageMetadataSearch
{
    public function __construct(
        private ObjectStorageMetadataRepository $metadata,
        private ObjectStorageAccessAuthorizer $access,
    ) {}

    /** @return list<ObjectStorageMetadataSnapshot> */
    public function byReferencePrefix(
        string $scope,
        string $referencePrefix,
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
        int $maximumResults = 50,
    ): array {
        if (! in_array($contextKind, ['main', 'provider', 'organization', 'unit'], true)
            || $maximumResults < 1 || $maximumResults > 100
            || $reason === '' || $reason !== trim($reason) || strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Object storage metadata search is unavailable.');
        }
        $searchReference = ObjectStorageReference::fromStrings($scope, $referencePrefix);
        return DB::transaction(function () use (
            $scope, $referencePrefix, $contextKind, $context, $actor, $reason, $maximumResults, $searchReference,
        ): array {
            SecurityChangeFence::acquire();
            try {
                $this->access->authorize(new ObjectStorageAccessRequest(
                    $searchReference, $actor, $context, 'storage.metadata.search',
                ));
            } catch (InvalidArgumentException) {
                return [];
            }

            $results = [];
            $after = null;
            do {
                $query = DB::table('object_storage_objects')
                    ->where('scope', $scope)
                    ->where('context_kind', $contextKind)
                    ->where('context_id', $context->value)
                    ->where('stable_reference', 'like', addcslashes($referencePrefix, '\\%_').'%');
                if ($after !== null) {
                    $query->where('stable_reference', '>', $after);
                }
                // Page through raw candidates so denied objects cannot influence
                // the visible-result limit or reveal their count through an error.
                $rows = $query->orderBy('stable_reference')->limit(100)->get(['scope', 'stable_reference']);
                foreach ($rows as $row) {
                    $after = DatabaseRow::string($row, 'stable_reference');
                    $reference = ObjectStorageReference::fromStrings(
                        DatabaseRow::string($row, 'scope'), $after,
                    );
                    try {
                        $this->access->authorize(new ObjectStorageAccessRequest(
                            $reference, $actor, $context, 'storage.metadata.search',
                        ));
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                    $snapshot = $this->metadata->inspect($reference, $context, $actor, $reason);
                    // Metadata reads can outlive the object-level decision. Recheck
                    // before exposing each snapshot while the shared fence is held.
                    try {
                        $this->access->authorize(new ObjectStorageAccessRequest(
                            $reference, $actor, $context, 'storage.metadata.search',
                        ));
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                    $results[] = $snapshot;
                    if (count($results) > $maximumResults) {
                        throw new InvalidArgumentException('Object storage metadata search requires a narrower prefix.');
                    }
                }
            } while ($rows->count() === 100);

            return $results;
        }, 3);
    }
}
