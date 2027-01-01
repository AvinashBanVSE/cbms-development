<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\DomainTransactionBoundary;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Installation\InstallationFinalizationAdmission;
use App\Application\Installation\InstallationStagingPlan;
use App\Application\Installation\InstallationStagingReconciliation;
use App\Application\Installation\ProtectedConsoleAuthority;
use App\Application\Installation\ProtectedConsolePurpose;
use App\Application\Installation\ProtectedInstallationCredentialMaterial;
use App\Application\Installation\ProtectedInstallationCredentialMaterialProvider;
use App\Application\Installation\ProtectedInstallationFinalizationReadiness;
use App\Application\Installation\ProtectedInstallationFinalizationWriter;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProtectedInstallationFinalizationWriterRequestKeyTest extends TestCase
{
    public function test_writer_rejects_invalid_request_keys_before_execution_or_console_access(): void
    {
        $console = new class implements ProtectedConsoleAuthority
        {
            public int $calls = 0;

            public function assertAuthorized(CanonicalIdentifier $target, ProtectedConsolePurpose $purpose): void
            {
                $this->calls++;
            }
        };
        $readiness = new class implements ProtectedInstallationFinalizationReadiness
        {
            public function assertReady(InstallationStagingPlan $plan, InstallationStagingReconciliation $reconciliation): void {}
        };
        $credentials = new class implements ProtectedInstallationCredentialMaterialProvider
        {
            public function material(InstallationStagingPlan $plan, InstallationFinalizationAdmission $admission): ProtectedInstallationCredentialMaterial
            {
                throw new InvalidArgumentException('Credential material must not be requested.');
            }
        };
        $transactions = new ExecutionTransaction(new EventRegistry);
        $writer = new ProtectedInstallationFinalizationWriter(
            new DomainTransactionBoundary($transactions), $console, $transactions, $readiness, $credentials,
        );
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $plan = new InstallationStagingPlan(
            $target, 'secret-one', 1, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            'operator-proof', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], $account, 'owner@example.test', 'both_required', str_repeat('a', 64),
        );
        $reconciliation = new InstallationStagingReconciliation(
            $target, 'secret-one', 1, str_repeat('a', 64), CarbonImmutable::now(),
        );
        $admission = new InstallationFinalizationAdmission(
            $target, 'secret-one', 1, str_repeat('a', 64), str_repeat('b', 64), CarbonImmutable::now(),
        );

        foreach (["unsafe\nkey", "unsafe\x7Fkey", "unsafe\xFFkey"] as $requestKey) {
            try {
                $writer->commit($plan, $reconciliation, $admission, $requestKey);
                self::fail('Invalid installation request key was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Installation finalization request unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, $console->calls);
    }
}
