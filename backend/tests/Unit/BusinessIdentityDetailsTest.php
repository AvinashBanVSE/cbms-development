<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\BusinessIdentity\BusinessIdentityDetails;
use App\Domain\BusinessIdentity\BusinessKind;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BusinessIdentityDetailsTest extends TestCase
{
    public function test_provider_requires_complete_legal_identity(): void
    {
        $details = new BusinessIdentityDetails('Trading identity', null, null);

        $this->expectException(InvalidArgumentException::class);
        $details->assertEligibleFor(BusinessKind::Provider);
    }

    public function test_organization_requires_complete_legal_identity(): void
    {
        $details = new BusinessIdentityDetails('Trading identity', null, null);

        $this->expectException(InvalidArgumentException::class);
        $details->assertEligibleFor(BusinessKind::Organization);
    }

    public function test_distributor_can_have_a_professional_identity_without_own_legal_identity(): void
    {
        $details = new BusinessIdentityDetails('Distributor trading identity', null, null);

        $details->assertEligibleFor(BusinessKind::Distributor);
        self::assertNull($details->legalName);
        self::assertNull($details->legalForm);
    }

    public function test_shop_can_have_a_professional_identity_without_own_legal_identity(): void
    {
        $details = new BusinessIdentityDetails('Shop trading identity', null, null);

        $details->assertEligibleFor(BusinessKind::Shop);
        self::assertNull($details->legalName);
        self::assertNull($details->legalForm);
    }

    public function test_legal_identity_fields_must_be_complete(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BusinessIdentityDetails('Trading identity', 'Legal name', null);
    }

    public function test_professional_identity_name_must_be_nonempty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BusinessIdentityDetails('   ', 'Legal name', 'Company');
    }

    public function test_identity_text_accepts_the_exact_character_limits(): void
    {
        $details = new BusinessIdentityDetails(str_repeat('é', 255), str_repeat('法', 255), str_repeat('x', 100));

        $details->assertEligibleFor(BusinessKind::Provider);
        self::assertSame(255, mb_strlen($details->tradingName, 'UTF-8'));
        self::assertSame(255, mb_strlen($details->legalName ?? '', 'UTF-8'));
        self::assertSame(100, mb_strlen($details->legalForm ?? '', 'UTF-8'));
    }

    public function test_identity_text_over_the_character_limits_is_rejected(): void
    {
        foreach ([
            [str_repeat('t', 256), 'Legal name', 'Company'],
            ['Trading name', str_repeat('法', 256), 'Company'],
            ['Trading name', 'Legal name', str_repeat('x', 101)],
        ] as [$tradingName, $legalName, $legalForm]) {
            try {
                new BusinessIdentityDetails($tradingName, $legalName, $legalForm);
                self::fail('An overlong Business Identity field was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }
}
