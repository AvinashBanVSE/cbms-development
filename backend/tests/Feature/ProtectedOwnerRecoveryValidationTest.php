<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\DomainTransactionBoundary;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Installation\ProtectedConsoleAuthority;
use App\Application\Installation\ProtectedConsolePurpose;
use App\Application\Installation\ProtectedInstallationBoundary;
use App\Application\Installation\ProtectedOwnerRecovery;
use App\Application\Installation\ProtectedOwnerRecoveryEffects;
use App\Application\Installation\ProtectedRecoveryAccess;
use App\Application\Security\AdministrativeRecoveryPurpose;
use App\Application\Security\DeliveredOtp;
use App\Application\Security\RestrictedProofs;
use App\Application\Security\SecretVerifier;
use App\Domain\AccountIdentity\AccountState;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use Tests\TestCase;

final class ProtectedOwnerRecoveryValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_recovery_and_restore_reject_control_bytes_and_malformed_utf8_before_confirmation(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $console = new class implements ProtectedConsoleAuthority
        {
            public function assertAuthorized(CanonicalIdentifier $target, ProtectedConsolePurpose $purpose): void {}
        };
        $installation = new ProtectedInstallationBoundary(
            new DomainTransactionBoundary(new ExecutionTransaction(new EventRegistry)),
            $console,
        );
        $verifier = new SecretVerifier;
        $proofs = new RestrictedProofs($verifier, new DeliveredOtp($verifier));
        $effects = new class implements ProtectedOwnerRecoveryEffects
        {
            public int $confirmations = 0;

            public function confirm(
                CanonicalIdentifier $target,
                CanonicalIdentifier $account,
                string $operation,
                string $reason,
            ): string {
                $this->confirmations++;

                return 'qualified-console-operator';
            }

            public function initiated(
                CanonicalIdentifier $target,
                CanonicalIdentifier $account,
                CanonicalIdentifier $flow,
                AdministrativeRecoveryPurpose $purpose,
                string $operator,
                string $reason,
            ): void {}

            public function completed(
                CanonicalIdentifier $account,
                CanonicalIdentifier $flow,
                AdministrativeRecoveryPurpose $purpose,
            ): void {}

            public function restored(CanonicalIdentifier $target, CanonicalIdentifier $account, AccountState $before,
                int $version, string $operator, string $reason): void {}
        };
        $recovery = new ProtectedOwnerRecovery(new ProtectedRecoveryAccess($installation, $target), $proofs, $effects);

        foreach (["line\nbreak", "control\x01byte", "delete\x7fbyte", "malformed\xFFutf8"] as $reason) {
            foreach ([
                fn () => $recovery->begin($account, AdministrativeRecoveryPurpose::Combined, $reason),
                fn () => $recovery->restore($account, AccountState::Suspended, 2, $reason),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('Unsafe protected recovery reason was accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame('Protected recovery unavailable.', $exception->getMessage());
                }
            }
        }

        self::assertSame(0, $effects->confirmations);
    }
}
