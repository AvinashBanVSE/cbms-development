<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationPlan;
use App\Application\Provisioning\CreationPrerequisites;
use App\Application\Provisioning\FailClosedCreationPrerequisites;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use Tests\TestCase;

final class CreationPrerequisitesCompositionTest extends TestCase
{
    public function test_internal_creation_prerequisites_resolve_to_fail_closed_composition(): void
    {
        self::assertInstanceOf(FailClosedCreationPrerequisites::class, app(CreationPrerequisites::class));
    }

    public function test_every_unqualified_creation_prerequisite_denies(): void
    {
        $account = CanonicalIdentifier::generate();
        $actor = TrustedContext::fromVerifiedFacts(
            $account,
            $account,
            'main',
            CanonicalIdentifier::generate(),
            'provisioning',
        );
        $business = CanonicalIdentifier::generate();
        $plan = new CreationPlan($business, BusinessKind::Provider, null, null);
        $prerequisites = new FailClosedCreationPrerequisites;

        foreach ([
            static fn () => $prerequisites->assertCurrentCreator($actor, $plan),
            static fn () => $prerequisites->assertCommercialBeforeAccount($actor, $plan, $business, 'attempt'),
            static fn () => $prerequisites->assertCompleteAuthorityAndCapacity(
                $actor, $plan, $business, $account, 'attempt',
            ),
        ] as $check) {
            try {
                $check();
                self::fail('An unqualified creation prerequisite allowed internal creation.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Creation prerequisites are unavailable.', $exception->getMessage());
            }
        }
    }
}
