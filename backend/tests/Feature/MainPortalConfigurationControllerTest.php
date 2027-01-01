<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Configuration\MainPortalConfigurationGatewayContract;
use App\Application\Configuration\MainPortalBusinessPresentationSettingsGateway;
use App\Application\Configuration\MainPortalConfigurationOverviewGateway;
use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\TrustedIngressProvider;
use App\Http\Controllers\MainPortalConfigurationController;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Http\Request;
use Tests\TestCase;

final class MainPortalConfigurationControllerTest extends TestCase
{
    public function test_owner_overview_binds_authenticated_ingress_and_session_to_the_read_gateway(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $ingress = CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4);
        $ingressProvider = $this->createMock(TrustedIngressProvider::class);
        $ingressProvider->expects(self::once())->method('resolve')->with(self::isInstanceOf(Request::class))
            ->willReturn($ingress);
        $gateway = $this->createMock(MainPortalConfigurationOverviewGateway::class);
        $gateway->expects(self::once())->method('read')->with(
            $target, $ingress, $account, $session, 'session-secret',
        )->willReturn([
            'portal' => 'portal-reference', 'owner' => $account->value,
            'settings' => [['key' => 'platform.date_display_format', 'effective' => 'DD/MM/YYYY']],
            'operations' => [],
        ]);
        $request = Request::create('/main-portal/configuration/overview', 'POST', [
            'account' => $account->value, 'session' => $session->value, 'secret' => 'session-secret',
        ]);
        $request->setContainer($this->app);
        $request->setRedirector($this->app['redirect']);
        $controller = new MainPortalConfigurationController(
            $this->createMock(MainPortalConfigurationGatewayContract::class), $ingressProvider,
        );

        $response = $controller->overview($request, $target->value, $gateway);

        self::assertSame('portal-reference', $response->getData(true)['portal']);
        self::assertSame($account->value, $response->getData(true)['owner']);
        self::assertSame('DD/MM/YYYY', $response->getData(true)['settings'][0]['effective']);
    }

    public function test_business_presentation_controller_binds_validated_scope_to_main_portal_gateway(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $scope = CanonicalIdentifier::generate();
        $requestKey = CanonicalIdentifier::generate();
        $ingress = CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4);
        $ingressProvider = $this->createMock(TrustedIngressProvider::class);
        $ingressProvider->expects(self::once())->method('resolve')->with(self::isInstanceOf(Request::class))
            ->willReturn($ingress);
        $gateway = $this->createMock(MainPortalBusinessPresentationSettingsGateway::class);
        $gateway->expects(self::once())->method('set')->with(
            $target, $ingress, $account, $session, 'session-secret', 'provider', $scope,
            'platform.date_display_format', 'YYYY-MM-DD', 3, $requestKey, 'update provider presentation',
        )->willReturn(4);
        $request = Request::create('/configuration/business-presentation', 'POST', [
            'account' => $account->value,
            'session' => $session->value,
            'secret' => 'session-secret',
            'scope_kind' => 'provider',
            'scope_id' => $scope->value,
            'key' => 'platform.date_display_format',
            'value' => 'YYYY-MM-DD',
            'expected_revision' => 3,
            'request_key' => $requestKey->value,
            'reason' => 'update provider presentation',
        ]);
        $request->setContainer($this->app);
        $request->setRedirector($this->app['redirect']);
        $controller = new MainPortalConfigurationController(
            $this->createMock(MainPortalConfigurationGatewayContract::class), $ingressProvider,
        );

        $response = $controller->businessPresentation($request, $target->value, $gateway);

        self::assertSame(['revision' => 4, 'serving' => false], $response->getData(true));
    }

    public function test_business_presentation_controller_rejects_unknown_scope_before_gateway(): void
    {
        $target = CanonicalIdentifier::generate();
        $gateway = $this->createMock(MainPortalBusinessPresentationSettingsGateway::class);
        $gateway->expects(self::never())->method('set');
        $request = Request::create('/configuration/business-presentation', 'POST', [
            'account' => CanonicalIdentifier::generate()->value,
            'session' => CanonicalIdentifier::generate()->value,
            'secret' => 'session-secret',
            'scope_kind' => 'main',
            'scope_id' => CanonicalIdentifier::generate()->value,
            'key' => 'platform.date_display_format',
            'value' => 'YYYY-MM-DD',
            'expected_revision' => 0,
            'request_key' => CanonicalIdentifier::generate()->value,
            'reason' => 'reject unregistered scope',
        ]);
        $request->setContainer($this->app);
        $request->setRedirector($this->app['redirect']);
        $controller = new MainPortalConfigurationController(
            $this->createMock(MainPortalConfigurationGatewayContract::class),
            $this->createMock(TrustedIngressProvider::class),
        );

        try {
            $controller->businessPresentation($request, $target->value, $gateway);
            self::fail('Main Portal business presentation accepted an unregistered scope.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('scope_kind', $exception->errors());
        }
    }

    public function test_business_presentation_controller_rejects_non_string_setting_before_ingress(): void
    {
        $ingressProvider = $this->createMock(TrustedIngressProvider::class);
        $ingressProvider->expects(self::never())->method('resolve');
        $gateway = $this->createMock(MainPortalBusinessPresentationSettingsGateway::class);
        $gateway->expects(self::never())->method('set');
        $request = Request::create('/configuration/business-presentation', 'POST', [
            'account' => CanonicalIdentifier::generate()->value,
            'session' => CanonicalIdentifier::generate()->value,
            'secret' => 'session-secret',
            'scope_kind' => 'organization',
            'scope_id' => CanonicalIdentifier::generate()->value,
            'key' => 'platform.date_display_format',
            'value' => ['YYYY-MM-DD'],
            'expected_revision' => 0,
            'request_key' => CanonicalIdentifier::generate()->value,
            'reason' => 'reject malformed setting value',
        ]);
        $request->setContainer($this->app);
        $request->setRedirector($this->app['redirect']);
        $controller = new MainPortalConfigurationController(
            $this->createMock(MainPortalConfigurationGatewayContract::class), $ingressProvider,
        );

        try {
            $controller->businessPresentation($request, CanonicalIdentifier::generate()->value, $gateway);
            self::fail('A non-string setting value reached trusted ingress.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('value', $exception->errors());
        }
    }

    public function test_business_presentation_controller_forwards_each_registered_customer_scope(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $requestKey = CanonicalIdentifier::generate();
        $ingress = CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4);
        $ingressProvider = $this->createMock(TrustedIngressProvider::class);
        $ingressProvider->expects(self::exactly(3))->method('resolve')->willReturn($ingress);
        $scopes = [];
        $gateway = $this->createMock(MainPortalBusinessPresentationSettingsGateway::class);
        $gateway->expects(self::exactly(3))->method('set')->willReturnCallback(
            function (CanonicalIdentifier $actualTarget, CanonicalIngress $actualIngress,
                CanonicalIdentifier $actualAccount, CanonicalIdentifier $actualSession, string $secret,
                string $kind, CanonicalIdentifier $scope, string $key, mixed $value, int $revision,
                CanonicalIdentifier $actualRequestKey, string $reason) use (
                    $target, $account, $session, $ingress, $requestKey, &$scopes,
                ): int {
                self::assertSame($target, $actualTarget);
                self::assertSame($ingress, $actualIngress);
                self::assertSame($account, $actualAccount);
                self::assertSame($session, $actualSession);
                self::assertSame('synthetic-session-secret', $secret);
                self::assertSame('platform.week_start_day', $key);
                self::assertSame('Sunday', $value);
                self::assertSame(0, $revision);
                self::assertSame($requestKey, $actualRequestKey);
                self::assertSame('update registered customer presentation', $reason);
                $scopes[] = [$kind, $scope];

                return 1;
            },
        );
        $controller = new MainPortalConfigurationController(
            $this->createMock(MainPortalConfigurationGatewayContract::class), $ingressProvider,
        );

        foreach (['organization', 'distributor', 'shop'] as $kind) {
            $scope = CanonicalIdentifier::generate();
            $request = Request::create('/configuration/business-presentation', 'POST', [
                'account' => $account->value,
                'session' => $session->value,
                'secret' => 'synthetic-session-secret',
                'scope_kind' => $kind,
                'scope_id' => $scope->value,
                'key' => 'platform.week_start_day',
                'value' => 'Sunday',
                'expected_revision' => 0,
                'request_key' => $requestKey->value,
                'reason' => 'update registered customer presentation',
            ]);
            $request->setContainer($this->app);
            $request->setRedirector($this->app['redirect']);

            self::assertSame(['revision' => 1, 'serving' => false],
                $controller->businessPresentation($request, $target->value, $gateway)->getData(true));
            self::assertSame([$kind, $scope], $scopes[array_key_last($scopes)]);
        }
    }

    public function test_configuration_route_rejects_missing_authenticated_change_fields_before_gateway(): void
    {
        $gateway = $this->createMock(MainPortalConfigurationGatewayContract::class);
        $gateway->expects(self::never())->method('writeSessionPolicy');
        $gateway->expects(self::never())->method('writeSecurityPolicy');
        $this->app->instance(MainPortalConfigurationGatewayContract::class, $gateway);

        $this->postJson('/api/v1/main-portal/'.CanonicalIdentifier::generate()->value.'/configuration/session', [])
            ->assertStatus(422)->assertExactJson(['message' => 'The request is invalid.']);
    }

    public function test_configuration_route_delegates_a_bounded_non_serving_security_change(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $gateway = $this->createMock(MainPortalConfigurationGatewayContract::class);
        $gateway->expects(self::once())->method('writeSecurityPolicy')->willReturn('configuration-attempt');
        $this->app->instance(MainPortalConfigurationGatewayContract::class, $gateway);
        $ingress = $this->createMock(TrustedIngressProvider::class);
        $ingress->expects(self::once())->method('resolve')->with(self::isInstanceOf(Request::class))
            ->willReturn(CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4));
        $this->app->instance(TrustedIngressProvider::class, $ingress);

        $this->postJson('/api/v1/main-portal/'.$target->value.'/configuration/security', [
            'account' => $account->value, 'session' => $session->value, 'secret' => 'session-secret',
            'password' => 'fresh-password', 'operation' => 'security_policy.configure',
            'values' => ['security.login_mfa' => true], 'expected_revisions' => ['security.login_mfa' => 2],
            'request_key' => 'configuration-request-01',
        ])->assertOk()->assertExactJson(['attempt' => 'configuration-attempt', 'serving' => false]);
    }

    public function test_configuration_route_delegates_a_bounded_non_serving_session_change(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $gateway = $this->createMock(MainPortalConfigurationGatewayContract::class);
        $gateway->expects(self::once())->method('writeSessionPolicy')->willReturn('session-configuration-attempt');
        $this->app->instance(MainPortalConfigurationGatewayContract::class, $gateway);
        $ingress = $this->createMock(TrustedIngressProvider::class);
        $ingress->expects(self::once())->method('resolve')->with(self::isInstanceOf(Request::class))
            ->willReturn(CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4));
        $this->app->instance(TrustedIngressProvider::class, $ingress);

        $this->postJson('/api/v1/main-portal/'.$target->value.'/configuration/session', [
            'account' => $account->value, 'session' => $session->value, 'secret' => 'session-secret',
            'password' => 'fresh-password', 'mfa_code' => '123456', 'operation' => 'session_policy.configure',
            'values' => ['session.web_minutes' => 30, 'session.idle_minutes' => 15],
            'expected_revisions' => ['session.web_minutes' => 2, 'session.idle_minutes' => 1],
            'request_key' => 'session-configuration-request-01', 'controlled_retry' => true,
        ])->assertOk()->assertExactJson(['attempt' => 'session-configuration-attempt', 'serving' => false]);
    }
}
