<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Group 13 13.08.R04-R07, R10-R17 and R20-R22 request boundary. */
final class ArchiveRestoreRequestLifecycle
{
    public static function plan(
        CanonicalIdentifier $operationId,
        ArchiveManifest $source,
        int $sourceArchiveVersion,
        string $destinationContext,
        ArchiveRestoreMode $mode,
        string $purpose,
        ?string $targetIdentity,
        ?string $expectedTargetState,
        ?int $expectedTargetVersion,
        ArchiveRestoreRequestEvidence $evidence,
    ): ArchiveRestorePlan {
        if (! $source->isVerified()
            || $sourceArchiveVersion < 1
            || ! self::isSafeRequiredText($destinationContext)
            || ! self::isSafeRequiredText($purpose)
            || ($targetIdentity !== null && ! self::isSafeRequiredText($targetIdentity))
            || ($expectedTargetState !== null && ! self::isSafeRequiredText($expectedTargetState))
            || ($expectedTargetVersion !== null && $expectedTargetVersion < 0)
            || ! self::hasRequiredTargetBinding($mode, $targetIdentity, $expectedTargetState, $expectedTargetVersion)
            || ! $evidence->passesFor(
                $operationId,
                $source,
                $sourceArchiveVersion,
                $destinationContext,
                $mode,
                $purpose,
                $targetIdentity,
                $expectedTargetState,
                $expectedTargetVersion,
            )) {
            throw new InvalidArgumentException('Archive restore request is not eligible.');
        }

        return new ArchiveRestorePlan(
            $operationId,
            $source->archiveId,
            $sourceArchiveVersion,
            $source->fingerprint(),
            $source->scope,
            $source->sourceContext,
            $source->sourceCutoff,
            $destinationContext,
            $mode,
            $purpose,
            $targetIdentity,
            $expectedTargetState,
            $expectedTargetVersion,
            true,
            true,
            true,
        );
    }

    private static function isSafeRequiredText(string $value): bool
    {
        return trim($value) !== '' && preg_match('/\p{Cc}/u', $value) === 0;
    }

    private static function hasRequiredTargetBinding(
        ArchiveRestoreMode $mode,
        ?string $targetIdentity,
        ?string $expectedTargetState,
        ?int $expectedTargetVersion,
    ): bool {
        if ($mode === ArchiveRestoreMode::IsolatedInspection
            && $targetIdentity === null && $expectedTargetState === null && $expectedTargetVersion === null) {
            return true;
        }

        return $targetIdentity !== null && $expectedTargetVersion !== null
            && ($expectedTargetVersion === 0 || $expectedTargetState !== null);
    }
}
