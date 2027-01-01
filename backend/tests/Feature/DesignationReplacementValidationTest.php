<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\AccountIdentity\DesignationReplacement;
use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use Tests\TestCase;

final class DesignationReplacementValidationTest extends TestCase
{
    public function test_invalid_audit_reasons_are_rejected_before_authorization_or_persistence(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
            {
                $this->calls++;
            }
        };
        $writer = new DesignationReplacement(app(CentralAuthorization::class), $guard);
        $actor = CanonicalIdentifier::generate();
        $context = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', $actor, 'account.security');

        foreach (["unsafe\nreason", "unsafe\x7Freason", "unsafe\xFFreason"] as $reason) {
            try {
                $writer->replace(
                    $context,
                    CanonicalIdentifier::generate(),
                    'unused-secret',
                    CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(),
                    1,
                    $reason,
                );
                self::fail('Designation replacement accepted an invalid audit reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Designation replacement unavailable.', $exception->getMessage());
                self::assertSame(0, $guard->calls);
            }
        }
    }
}
