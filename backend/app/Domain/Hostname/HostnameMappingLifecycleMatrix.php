<?php

declare(strict_types=1);

namespace App\Domain\Hostname;

/** Exhaustive directed state graph; prerequisites remain enforced by owner-domain evidence. */
final class HostnameMappingLifecycleMatrix
{
    public static function permits(HostnameMappingState $current, HostnameMappingState $next): bool
    {
        return in_array($next, self::allowedNextStates($current), true);
    }

    /** @return list<HostnameMappingState> */
    public static function allowedNextStates(HostnameMappingState $current): array
    {
        return match ($current) {
            HostnameMappingState::PendingVerification => [
                HostnameMappingState::Verified,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Verified => [
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::PendingRouting => [
                HostnameMappingState::PendingTls,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::PendingTls => [
                HostnameMappingState::Ready,
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Ready => [
                HostnameMappingState::Active,
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingTls,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Active => [
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Suspended => [
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Failed => [
                HostnameMappingState::PendingVerification,
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingTls,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Releasing => [HostnameMappingState::Released],
            HostnameMappingState::Released => [],
        };
    }
}
