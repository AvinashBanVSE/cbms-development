<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Authorization\RoleCommand;
use App\Application\Authorization\RoleOwner;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RoleCommandTest extends TestCase
{
    public function test_control_bearing_or_malformed_audit_reason_is_rejected(): void
    {
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());

        foreach (["Create\nrole", "Create\x7Frole", "Create\xFFrole"] as $reason) {
            try {
                new RoleCommand('roles.create', $owner, $reason, name: 'Dispatch');
                self::fail('Invalid role audit reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid Role command.', $exception->getMessage());
            }
        }
    }

    public function test_control_bearing_or_malformed_role_name_is_rejected(): void
    {
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());

        foreach (["Role\tname", "Role\x01name", "Role\x7Fname", "Role\xFFname"] as $name) {
            try {
                new RoleCommand('roles.create', $owner, 'Create role', name: $name);
                self::fail('Invalid role name was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid Role command.', $exception->getMessage());
            }
        }
    }

    public function test_control_bearing_or_malformed_template_name_is_rejected(): void
    {
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());

        foreach (["Template\tname", "Template\x01name", "Template\x7Fname", "Template\xFFname"] as $name) {
            try {
                new RoleCommand('roles.create_with_template', $owner, 'Create role',
                    name: 'Dispatch', templateName: $name);
                self::fail('Invalid template name was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid Role command.', $exception->getMessage());
            }
        }
    }

    public function test_permission_selection_must_be_a_unique_list_of_canonical_ids(): void
    {
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());
        $permission = CanonicalIdentifier::generate()->value;
        foreach ([
            [$permission, $permission],
            ['named' => $permission],
            [17],
        ] as $permissions) {
            try {
                new RoleCommand('roles.create', $owner, 'Create role', name: 'Dispatch', permissions: $permissions);
                self::fail('Malformed role permission selection was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid Role command.', $exception->getMessage());
            }
        }
    }

    public function test_valid_role_permission_selection_is_canonicalized(): void
    {
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());
        $first = CanonicalIdentifier::generate()->value;
        $second = CanonicalIdentifier::generate()->value;
        $expected = [$first, $second];
        sort($expected, SORT_STRING);

        $command = new RoleCommand('roles.create', $owner, 'Create role', name: 'Dispatch', permissions: [$second, $first]);

        self::assertSame($expected, $command->permissions);
    }
}
