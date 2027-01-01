<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorizationCatalogue;
use App\Application\Authorization\EntityRoles;
use App\Application\Authorization\RoleChangeAuthority;
use App\Application\Authorization\RoleOwner;
use App\Application\Authorization\RoleTemplates;
use App\Application\Execution\OperationRegistry;
use App\Shared\Configuration\TypedConfiguration;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class RoleAndTemplateNameValidationTest extends TestCase implements RoleChangeAuthority
{
    use DatabaseTransactions;

    private int $authorizationCalls = 0;

    public function assertCurrent(
        string $operation,
        RoleOwner $owner,
        CanonicalIdentifier $record,
        array $before,
        array $after,
        array $affectedAccounts,
    ): void {
        $this->authorizationCalls++;
    }

    public function test_direct_role_and_template_writers_reject_invalid_names_before_authorization(): void
    {
        $catalogue = new AuthorizationCatalogue;
        $catalogue->synchronizeFoundation(new OperationRegistry(new TypedConfiguration));
        $templates = new RoleTemplates($catalogue, $this);
        $roles = new EntityRoles($catalogue, $templates, $this);
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());
        $invalidNames = ["Role\tname", "Role\x01name", "Role\x7Fname", "Role\xFFname"];

        foreach ($invalidNames as $name) {
            try {
                $roles->create($owner, $name, '', []);
                self::fail('Role writer accepted an invalid name.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Role name unavailable.', $exception->getMessage());
            }
            try {
                $templates->create($owner, $name, []);
                self::fail('Template writer accepted an invalid name.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Template creation is ineligible.', $exception->getMessage());
            }
        }

        self::assertSame(0, $this->authorizationCalls);
        self::assertSame(0, DB::table('authorization_roles')->where('owner_id', $owner->id->value)->count());
        self::assertSame(0, DB::table('authorization_templates')->where('owner_id', $owner->id->value)->count());
    }
}
