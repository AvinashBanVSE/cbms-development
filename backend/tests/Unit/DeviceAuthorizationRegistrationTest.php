<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Authorization\FoundationAuthorization;
use App\Application\Execution\OperationRegistry;
use App\Shared\Configuration\TypedConfiguration;
use PHPUnit\Framework\TestCase;

final class DeviceAuthorizationRegistrationTest extends TestCase
{
    public function test_device_permission_metadata_is_explicit_and_applies_to_each_business_context(): void
    {
        $operations = new OperationRegistry(new TypedConfiguration);
        $permissions = FoundationAuthorization::register($operations);
        $devicePermissions = array_values(array_filter(
            $permissions,
            static fn (array $permission): bool => in_array($permission['key'], FoundationAuthorization::DEVICE_OPERATIONS, true),
        ));

        self::assertSame(FoundationAuthorization::DEVICE_OPERATIONS, array_column($devicePermissions, 'key'));
        foreach ($devicePermissions as $permission) {
            self::assertSame('devices', $permission['resource']);
            self::assertSame('Sensitive', $permission['category']);
            self::assertSame(['main', 'provider', 'organization', 'distributor', 'shop'], $permission['types']);
            foreach (['main', 'provider', 'organization', 'unit'] as $context) {
                $operation = $operations->get($permission['key'], $context);
                self::assertSame('Security', $operation->owner);
                self::assertSame('Master §15.11.6; Group 04 SES.R007, SES.R021', $operation->source);
            }
        }
    }
}
