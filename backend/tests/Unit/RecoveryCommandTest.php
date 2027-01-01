<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Authorization\RoleOwner;
use App\Application\Security\AdministrativeRecoveryPurpose;
use App\Application\Security\RecoveryCommand;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecoveryCommandTest extends TestCase
{
    public function test_control_bearing_or_malformed_audit_reason_is_rejected(): void
    {
        $subject = CanonicalIdentifier::generate();
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());

        foreach (["Recover\ttarget", "Recover\x01target", "Recover\x7Ftarget", "Recover\xFFtarget"] as $reason) {
            try {
                new RecoveryCommand($subject, $owner, 1, 1, AdministrativeRecoveryPurpose::Password, $reason);
                self::fail('Invalid recovery audit reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Recovery unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_valid_unicode_audit_reason_is_preserved(): void
    {
        $command = new RecoveryCommand(
            CanonicalIdentifier::generate(),
            new RoleOwner('organization', CanonicalIdentifier::generate()),
            1,
            1,
            AdministrativeRecoveryPurpose::Password,
            'Récupérer le compte',
        );

        self::assertSame('Récupérer le compte', $command->reason);
    }
}
