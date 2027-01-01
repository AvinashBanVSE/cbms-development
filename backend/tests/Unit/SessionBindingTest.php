<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Execution\CanonicalIngress;
use App\Application\Security\SessionBinding;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SessionBindingTest extends TestCase
{
    public function test_web_binding_requires_exact_verified_ingress_and_has_no_device_generation(): void
    {
        $ingress = CanonicalIngress::fromVerifiedMapping('tenant.example.test', 'tenant.example.test', 'organization', 7);
        $binding = new SessionBinding('web', null, null, $ingress);

        self::assertNotNull($binding->ingress);
        self::assertSame('tenant.example.test', $binding->ingress->host);
        self::assertSame(7, $binding->ingress->generation);
        self::assertNull($binding->userActivationGeneration);
    }

    public function test_desktop_binding_is_instance_bound_and_has_no_user_activation_generation(): void
    {
        $binding = new SessionBinding('desktop', 'tenant-desktop-instance', 4, null);

        self::assertSame('tenant-desktop-instance', $binding->instance);
        self::assertSame(4, $binding->instanceGeneration);
        self::assertNull($binding->userActivationGeneration);
    }

    public function test_mobile_binding_carries_both_instance_and_user_activation_generations(): void
    {
        $binding = new SessionBinding('mobile', 'user-mobile-instance', 8, null, 3);

        self::assertSame(8, $binding->instanceGeneration);
        self::assertSame(3, $binding->userActivationGeneration);
    }

    public function test_device_binding_digest_changes_for_instance_or_activation_generation(): void
    {
        $mobile = new SessionBinding('mobile', 'instance-a', 4, null, 9);

        self::assertNotSame($mobile->digest(), (new SessionBinding('mobile', 'instance-b', 4, null, 9))->digest());
        self::assertNotSame($mobile->digest(), (new SessionBinding('mobile', 'instance-a', 5, null, 9))->digest());
        self::assertNotSame($mobile->digest(), (new SessionBinding('mobile', 'instance-a', 4, null, 10))->digest());
    }

    public function test_invalid_client_and_generation_combinations_are_rejected(): void
    {
        $invalidBindings = [
            ['web', null, null, null, null],
            ['web', 'instance', 1, null, null],
            ['desktop', null, null, null, null],
            ['desktop', 'instance', 0, null, null],
            ['desktop', str_repeat('x', 151), 1, null, null],
            ['mobile', 'instance', 1, null, null],
            ['mobile', 'instance', 1, null, 0],
            ['tablet', 'instance', 1, null, null],
        ];
        $rejected = 0;
        foreach ($invalidBindings as $arguments) {
            try {
                new SessionBinding(...$arguments);
            } catch (InvalidArgumentException) {
                $rejected++;

                continue;
            }

            self::fail('Invalid client binding was accepted.');
        }
        self::assertSame(count($invalidBindings), $rejected);
    }
}
