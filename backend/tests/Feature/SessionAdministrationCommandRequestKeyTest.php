<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Security\SessionAdministrationCommand;
use App\Application\Security\SessionAdministrationOperation;
use App\Application\Security\SessionAdministrationProof;
use App\Application\Security\SessionAdministrationTarget;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SessionAdministrationCommandRequestKeyTest extends TestCase
{
    public function test_request_key_is_bounded_by_persisted_utf8_bytes(): void
    {
        $account = CanonicalIdentifier::generate();
        $target = new SessionAdministrationTarget(CanonicalIdentifier::generate(), 1);
        $confirmation = CanonicalIdentifier::generate();
        $proof = new SessionAdministrationProof('fresh-password', null);

        $ascii = new SessionAdministrationCommand(SessionAdministrationOperation::RevokeSelected, $account,
            [$target], 'Reason', str_repeat('k', 150), $confirmation, $proof);
        $multibyte = new SessionAdministrationCommand(SessionAdministrationOperation::RevokeSelected, $account,
            [$target], 'Reason', str_repeat('é', 75), $confirmation, $proof);
        self::assertSame(150, strlen($ascii->requestKey));
        self::assertSame(150, strlen($multibyte->requestKey));

        foreach ([
            '   ',
            str_repeat('k', 151), str_repeat('é', 76), "invalid-\xff-utf8",
            "line\nkey", "line\rkey", "tab\tkey", "delete\x7fkey", "nul\0key",
        ] as $requestKey) {
            try {
                new SessionAdministrationCommand(SessionAdministrationOperation::RevokeSelected, $account,
                    [$target], 'Reason', $requestKey, $confirmation, $proof);
                self::fail('An oversized or unsafe request key was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
