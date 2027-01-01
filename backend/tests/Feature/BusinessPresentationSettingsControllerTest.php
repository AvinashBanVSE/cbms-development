<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Configuration\AuthorizedBusinessPresentationSettingsOperations;
use App\Application\Configuration\BusinessAccountPresentationSettingsGateway;
use App\Application\Configuration\BusinessPresentationSettings;
use App\Application\Configuration\BusinessPresentationSettingsGateway;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Execution\TrustedIngressProvider;
use App\Http\Controllers\BusinessPresentationSettingsController;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tests\TestCase;

final class BusinessPresentationSettingsControllerTest extends TestCase
{
    public function test_unregistered_scope_is_rejected_before_ingress_and_authorization(): void
    {
        $ingress = $this->createMock(TrustedIngressProvider::class);
        $ingress->expects(self::never())->method('resolve');
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::never())->method('businessGrant');
        $settings = new BusinessAccountPresentationSettingsGateway(
            new AuthorizedBusinessPresentationSettingsOperations(
                $authorization,
                new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
                    $this->app->make(\App\Shared\Configuration\TypedConfiguration::class),
                    $this->createMock(AuthorityChangeGuard::class),
                    new ExecutionTransaction(new EventRegistry),
                )),
            ),
        );
        $request = Request::create('/configuration/business-presentation', 'POST', []);
        $request->setContainer($this->app);
        $request->setRedirector($this->app['redirect']);
        $controller = new BusinessPresentationSettingsController($ingress);

        try {
            $controller->update($request, 'main', CanonicalIdentifier::generate()->value, $settings);
            self::fail('An unregistered Main scope was accepted by the business presentation controller.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business presentation setting scope is unavailable.', $exception->getMessage());
        }
    }
}
