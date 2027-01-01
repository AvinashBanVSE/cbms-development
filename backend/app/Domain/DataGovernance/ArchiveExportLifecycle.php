<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Group 13 13.08.R01-R05 and R09; 13.06 controls govern actual package delivery. */
final class ArchiveExportLifecycle
{
    public static function plan(
        CanonicalIdentifier $operationId,
        ArchiveManifest $archive,
        int $expectedArchiveVersion,
        string $purpose,
        ArchiveExportEvidence $evidence,
    ): ArchiveExportPlan {
        if (! $archive->isVerified()
            || $expectedArchiveVersion < 1
            || trim($purpose) === ''
            || ! $evidence->passesFor($operationId, $archive, $expectedArchiveVersion, $purpose)) {
            throw new InvalidArgumentException('Archive export is not eligible.');
        }

        return new ArchiveExportPlan(
            $operationId,
            $archive->archiveId,
            $expectedArchiveVersion,
            $archive->fingerprint(),
            $purpose,
            true,
            true,
            true,
        );
    }
}
