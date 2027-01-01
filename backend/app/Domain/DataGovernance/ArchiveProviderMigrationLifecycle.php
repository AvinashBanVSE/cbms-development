<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * Plans provider-neutral archive migration under the existing storage contract.
 * Group 13 13.07.R03, R05, R14, R20-R24.
 */
final class ArchiveProviderMigrationLifecycle
{
    public static function plan(
        CanonicalIdentifier $operationId,
        ArchiveManifest $sourceManifest,
        int $expectedArchiveVersion,
        int $expectedObjectVersion,
        ObjectStorageReference $currentObjectReference,
        ObjectStorageReference $destinationObjectReference,
        ArchiveProviderMigrationEvidence $evidence,
    ): ArchiveProviderMigrationPlan {
        if (! $sourceManifest->isVerified()
            || $expectedArchiveVersion < 1
            || ! $sourceManifest->containsStorageObjectVersion($currentObjectReference, $expectedObjectVersion)
            || $currentObjectReference->key() === $destinationObjectReference->key()
            || ! $evidence->passesFor(
                $operationId,
                $sourceManifest,
                $expectedArchiveVersion,
                $expectedObjectVersion,
                $currentObjectReference,
                $destinationObjectReference,
            )) {
            throw new InvalidArgumentException('Archive provider migration is not eligible.');
        }

        return new ArchiveProviderMigrationPlan(
            $operationId,
            $sourceManifest->archiveId,
            $sourceManifest->fingerprint(),
            $sourceManifest->sourceCutoff,
            $expectedArchiveVersion,
            $expectedObjectVersion,
            $currentObjectReference,
            $destinationObjectReference,
            true,
            true,
        );
    }
}
