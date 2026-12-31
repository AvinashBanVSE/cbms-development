<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Configuration\AuthorizedBusinessPresentationSettingsOperations;
use App\Application\Configuration\BusinessPresentationSettings;
use App\Application\Configuration\BusinessPresentationSettingsGateway;
use App\Application\Configuration\MainPortalBusinessPresentationSettingsGateway;
use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Security\MainPortalInstallationAccess;
use App\Shared\Configuration\TypedConfiguration;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use Tests\TestCase;

final class MainPortalBusinessPresentationSettingsGatewayTest extends TestCase
{
    public function test_main_portal_cannot_select_main_or_unknown_business_scope_for_override(): void
    {
        $installation = $this->createMock(MainPortalInstallationAccess::class);
        $installation->expects(self::never())->method('resolve');
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::never())->method('businessGrant');
        $authority = $this->createMock(AuthorityChangeGuard::class);
        $authority->expects(self::never())->method('verify');
        $operations = new AuthorizedBusinessPresentationSettingsOperations($authorization,
            new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
                app(TypedConfiguration::class), $authority,
                new ExecutionTransaction(new EventRegistry),
            )));
        $gateway = new MainPortalBusinessPresentationSettingsGateway($installation, $operations);

        foreach (['main', 'unknown'] as $kind) {
            try {
                $gateway->set(
                    CanonicalIdentifier::generate(),
                    CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4),
                    CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(),
                    'synthetic-session-secret',
                    $kind,
                    CanonicalIdentifier::generate(),
                    'platform.date_display_format',
                    'YYYY-MM-DD',
                    0,
                    CanonicalIdentifier::generate(),
                    'reject unsupported target',
                );
                self::fail('An unsupported presentation scope was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Business presentation setting scope is unavailable.', $exception->getMessage());
            }
        }
    }
}
