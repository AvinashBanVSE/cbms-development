<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Authorization\RoleOwner;
use App\Application\DataProtection\ProtectionCommand;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProtectionCommandTest extends TestCase
{
    public function test_control_bearing_or_malformed_audit_reason_is_rejected(): void
    {
        $owner = new RoleOwner('organization', CanonicalIdentifier::generate());
        $record = CanonicalIdentifier::generate();

        foreach (["Reason\twith tab", "Reason\x01with control", "Reason\x7Fwith delete", "Reason\xFFinvalid"] as $reason) {
            try {
                new ProtectionCommand('clearances.suspend', $owner, $record, 1, $reason);
                self::fail('Invalid data protection audit reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid protection command.', $exception->getMessage());
            }
        }
    }
}
