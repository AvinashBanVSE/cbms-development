<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Configuration\ReferenceData\MainPortalReferenceDataAdministrationGatewayContract;
use App\Application\Configuration\ReferenceData\ReferenceDataActiveSnapshot;
use App\Application\Configuration\ReferenceData\ReferenceDataImportBatch;
use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\TrustedIngressProvider;
use App\Http\Controllers\MainPortalReferenceDataController;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class MainPortalReferenceDataControllerTest extends TestCase
{
    public function test_stage_validates_input_and_binds_exact_source_to_installed_portal_gateway(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $ingress = CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4);
        $provider = $this->createMock(TrustedIngressProvider::class);
        $provider->expects(self::once())->method('resolve')->with(self::isInstanceOf(Request::class))->willReturn($ingress);
        $gateway = $this->createMock(MainPortalReferenceDataAdministrationGatewayContract::class);
        $gateway->expects(self::once())->method('stageCsv')->with(
            $target, $ingress, $account, $session, 'session-secret', 'india.states', 2,
            'authority-file:2026-04', "code,label\n01,Example\n", 'stage approved source data',
        )->willReturn('018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd001');
        $request = $this->request([
            'account' => $account->value, 'session' => $session->value, 'secret' => 'session-secret',
            'dataset' => 'india.states', 'version' => 2, 'source_reference' => 'authority-file:2026-04',
            'contents' => "code,label\n01,Example\n", 'reason' => 'stage approved source data',
        ]);

        $response = (new MainPortalReferenceDataController($provider))->stage($request, $target->value, $gateway);

        self::assertSame([
            'batch_reference' => '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd001', 'serving' => false,
        ], $response->getData(true));
    }

    public function test_invalid_dataset_is_rejected_before_ingress_or_gateway(): void
    {
        $provider = $this->createMock(TrustedIngressProvider::class);
        $provider->expects(self::never())->method('resolve');
        $gateway = $this->createMock(MainPortalReferenceDataAdministrationGatewayContract::class);
        $gateway->expects(self::never())->method('stageCsv');
        $request = $this->request([
            'account' => CanonicalIdentifier::generate()->value,
            'session' => CanonicalIdentifier::generate()->value,
            'secret' => 'session-secret', 'dataset' => '../states', 'version' => 1,
            'source_reference' => 'authority-file', 'contents' => "code,label\n01,Example\n",
            'reason' => 'reject invalid dataset',
        ]);

        try {
            (new MainPortalReferenceDataController($provider))->stage(
                $request, CanonicalIdentifier::generate()->value, $gateway,
            );
            self::fail('An invalid dataset identifier reached the reference-data gateway.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('dataset', $exception->errors());
        }
    }

    public function test_oversized_source_is_rejected_before_ingress_or_gateway(): void
    {
        $provider = $this->createMock(TrustedIngressProvider::class);
        $provider->expects(self::never())->method('resolve');
        $gateway = $this->createMock(MainPortalReferenceDataAdministrationGatewayContract::class);
        $gateway->expects(self::never())->method('stageCsv');
        $request = $this->request([
            'account' => CanonicalIdentifier::generate()->value,
            'session' => CanonicalIdentifier::generate()->value,
            'secret' => 'session-secret', 'dataset' => 'india.states', 'version' => 1,
            'source_reference' => 'authority-file',
            'contents' => str_repeat('x', ReferenceDataImportBatch::MAX_SOURCE_BYTES + 1),
            'reason' => 'reject oversized source before trusted ingress',
        ]);

        try {
            (new MainPortalReferenceDataController($provider))->stage(
                $request, CanonicalIdentifier::generate()->value, $gateway,
            );
            self::fail('An oversized reference-data source reached the gateway.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('contents', $exception->errors());
        }
    }

    public function test_activation_validates_and_binds_batch_and_idempotency_key(): void
    {
        $target = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $batch = CanonicalIdentifier::generate();
        $requestKey = CanonicalIdentifier::generate();
        $ingress = CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4);
        $provider = $this->createMock(TrustedIngressProvider::class);
        $provider->expects(self::once())->method('resolve')->willReturn($ingress);
        $gateway = $this->createMock(MainPortalReferenceDataAdministrationGatewayContract::class);
        $gateway->expects(self::once())->method('activate')->with(
            $target, $ingress, $account, $session, 'session-secret', $batch, $requestKey,
            'activate approved reference data',
        )->willReturn(new ReferenceDataActiveSnapshot(
            '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd002',
            ReferenceDataImportBatch::fromCsv('india.states', 2, 'authority-file:2026-04', "code,label\n01,Example\n"),
            1, $account, $requestKey, 'activate approved reference data', CarbonImmutable::parse('2026-04-10T00:00:00Z'),
        ));
        $request = $this->request([
            'account' => $account->value, 'session' => $session->value, 'secret' => 'session-secret',
            'batch_reference' => $batch->value, 'request_key' => $requestKey->value,
            'reason' => 'activate approved reference data',
        ]);

        $response = (new MainPortalReferenceDataController($provider))->activate($request, $target->value, $gateway);

        self::assertSame([
            'activation_reference' => '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd002',
            'dataset' => 'india.states', 'version' => 2, 'serving' => false,
        ], $response->getData(true));
    }

    /** @param array<string, mixed> $data */
    private function request(array $data): Request
    {
        $request = Request::create('/main-portal/reference-data', 'POST', $data);
        $request->setContainer($this->app);
        $request->setRedirector($this->app['redirect']);

        return $request;
    }
}
