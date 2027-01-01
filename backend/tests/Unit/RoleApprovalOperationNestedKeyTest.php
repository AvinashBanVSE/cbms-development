<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalSecureError;
use App\Application\Authorization\RoleApprovalOperation;
use PHPUnit\Framework\TestCase;

final class RoleApprovalOperationNestedKeyTest extends TestCase
{
    public function test_nested_request_keys_are_deterministic_and_domain_separated(): void
    {
        $key = hash('sha256', 'owning execution');

        self::assertSame(
            hash('sha256', json_encode(['role-creation', $key, 'roles.create'], JSON_THROW_ON_ERROR)),
            RoleApprovalOperation::nestedKey($key, 'roles.create'),
        );
        self::assertNotSame(
            RoleApprovalOperation::nestedKey($key, 'roles.create'),
            RoleApprovalOperation::nestedKey($key, 'clearances.expand'),
        );
    }

    public function test_nested_request_keys_reject_malformed_owners_and_unregistered_operations(): void
    {
        foreach ([
            ['not-a-sha256-key', 'roles.create'],
            [str_repeat('a', 64), 'roles.delete'],
            [str_repeat('a', 64), 'authorization.bypass'],
        ] as [$key, $operation]) {
            try {
                RoleApprovalOperation::nestedKey($key, $operation);
                self::fail('An invalid nested authorization request key was accepted.');
            } catch (ApprovalSecureError $exception) {
                self::assertSame('The approval operation is unavailable.', $exception->getMessage());
            }
        }
    }
}
