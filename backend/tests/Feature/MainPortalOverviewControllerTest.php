<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\TrustedIngressProvider;
use App\Application\Installation\MainPortalOperationalOverviewContract;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

final class MainPortalOverviewControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_protected_overview_response_disables_caching_of_owner_and_settings(): void
    {
        $target = CanonicalIdentifier::generate();
        $overview = $this->createMock(MainPortalOperationalOverviewContract::class);
        $overview->expects(self::once())->method('read')->with($target)->willReturn([
            'target' => $target->value,
            'portal' => CanonicalIdentifier::generate()->value,
            'owner' => CanonicalIdentifier::generate()->value,
            'installation' => 'installed',
            'generation' => 2,
            'settings' => [],
            'operations' => [],
        ]);
        $this->app->instance(MainPortalOperationalOverviewContract::class, $overview);

        $ingress = $this->createMock(TrustedIngressProvider::class);
        $ingress->expects(self::once())->method('resolve')->with(self::isInstanceOf(Request::class))
            ->willReturn(CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4));
        $this->app->instance(TrustedIngressProvider::class, $ingress);

        $this->getJson('/api/v1/main-portal/'.$target->value.'/overview')
            ->assertOk()->assertJsonPath('installation', 'installed')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0');
    }

    public function test_protected_overview_rejects_non_platform_ingress_before_read(): void
    {
        $target = CanonicalIdentifier::generate();
        $overview = $this->createMock(MainPortalOperationalOverviewContract::class);
        $overview->expects(self::never())->method('read');
        $this->app->instance(MainPortalOperationalOverviewContract::class, $overview);

        $ingress = $this->createMock(TrustedIngressProvider::class);
        $ingress->expects(self::once())->method('resolve')->with(self::isInstanceOf(Request::class))
            ->willReturn(CanonicalIngress::fromVerifiedMapping('outside.cbmsys.in', 'outside.cbmsys.in', 'external', 4));
        $this->app->instance(TrustedIngressProvider::class, $ingress);

        $this->getJson('/api/v1/main-portal/'.$target->value.'/overview')
            ->assertStatus(500)->assertExactJson(['message' => 'The request could not be completed.']);
    }
}
