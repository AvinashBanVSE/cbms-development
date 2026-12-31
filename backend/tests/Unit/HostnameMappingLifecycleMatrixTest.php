<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Hostname\HostnameMappingLifecycleMatrix;
use App\Domain\Hostname\HostnameMappingState;
use PHPUnit\Framework\TestCase;

final class HostnameMappingLifecycleMatrixTest extends TestCase
{
    public function test_the_exact_ten_states_have_only_the_approved_transitions(): void
    {
        $expected = [
            HostnameMappingState::PendingVerification->value => [
                HostnameMappingState::Verified,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Verified->value => [
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::PendingRouting->value => [
                HostnameMappingState::PendingTls,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::PendingTls->value => [
                HostnameMappingState::Ready,
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Ready->value => [
                HostnameMappingState::Active,
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingTls,
                HostnameMappingState::PendingVerification,
                HostnameMappingState::Failed,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Active->value => [HostnameMappingState::Suspended, HostnameMappingState::Releasing],
            HostnameMappingState::Suspended->value => [HostnameMappingState::PendingVerification, HostnameMappingState::Releasing],
            HostnameMappingState::Failed->value => [
                HostnameMappingState::PendingVerification,
                HostnameMappingState::PendingRouting,
                HostnameMappingState::PendingTls,
                HostnameMappingState::Suspended,
                HostnameMappingState::Releasing,
            ],
            HostnameMappingState::Releasing->value => [HostnameMappingState::Released],
            HostnameMappingState::Released->value => [],
        ];

        self::assertCount(10, HostnameMappingState::cases());
        foreach (HostnameMappingState::cases() as $current) {
            self::assertEqualsCanonicalizing($expected[$current->value], HostnameMappingLifecycleMatrix::allowedNextStates($current));
            foreach (HostnameMappingState::cases() as $next) {
                self::assertSame(
                    in_array($next, $expected[$current->value], true),
                    HostnameMappingLifecycleMatrix::permits($current, $next),
                    $current->value.' -> '.$next->value,
                );
            }
        }
    }

    public function test_only_active_can_serve_and_released_is_terminal(): void
    {
        foreach (HostnameMappingState::cases() as $state) {
            self::assertSame($state === HostnameMappingState::Active, $state->isServing());
            self::assertSame($state === HostnameMappingState::Released, $state->isTerminal());
            self::assertFalse(HostnameMappingLifecycleMatrix::permits($state, $state));
        }
    }
}
