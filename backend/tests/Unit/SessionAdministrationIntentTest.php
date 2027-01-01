<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Security\SessionAdministrationIntent;
use App\Application\Security\SessionAdministrationOperation;
use App\Application\Security\SessionAdministrationTarget;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SessionAdministrationIntentTest extends TestCase
{
    public function test_targets_must_be_a_nonempty_list_of_session_administration_targets(): void
    {
        foreach ([
            ['not-a-target'],
            ['named' => new SessionAdministrationTarget(CanonicalIdentifier::generate(), 1)],
            [],
        ] as $targets) {
            try {
                new SessionAdministrationIntent(
                    SessionAdministrationOperation::RevokeSelected,
                    CanonicalIdentifier::generate(),
                    $targets,
                    'Revoke selected session',
                );
                self::fail('Malformed session administration target selection was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid session administration intent.', $exception->getMessage());
            }
        }
    }
}
