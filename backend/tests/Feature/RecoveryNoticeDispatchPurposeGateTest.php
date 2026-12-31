<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationConsentPurposeContract;
use App\Application\Communication\RecoveryNoticeDispatchPurposeGate;
use App\Application\Communication\RecoveryNoticePurposeContract;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecoveryNoticeDispatchPurposeGateTest extends TestCase
{
    public function test_owner_approved_required_notice_contract_is_admitted(): void
    {
        RecoveryNoticeDispatchPurposeGate::assertEligible(
            RecoveryNoticePurposeContract::PURPOSE,
            RecoveryNoticePurposeContract::consentPurposeContract(),
        );

        self::assertTrue(RecoveryNoticePurposeContract::REQUIRED);
        self::assertFalse(RecoveryNoticePurposeContract::ORDINARY_PREFERENCES_MAY_SUPPRESS);
    }

    public function test_changed_independent_basis_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecoveryNoticeDispatchPurposeGate::assertEligible(
            RecoveryNoticePurposeContract::PURPOSE,
            new NotificationConsentPurposeContract(
                RecoveryNoticePurposeContract::PURPOSE,
                false,
                RecoveryNoticePurposeContract::CONSENT_CONTRACT_REFERENCE,
                'security.unapproved_basis',
            ),
        );
    }

    public function test_changed_consent_contract_identity_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecoveryNoticeDispatchPurposeGate::assertEligible(
            RecoveryNoticePurposeContract::PURPOSE,
            new NotificationConsentPurposeContract(
                RecoveryNoticePurposeContract::PURPOSE,
                false,
                'security.changed_recovery_contract',
                RecoveryNoticePurposeContract::BASIS_IDENTITY,
            ),
        );
    }

    public function test_wrong_purpose_is_rejected_even_with_a_registered_contract(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecoveryNoticeDispatchPurposeGate::assertEligible(
            'security.other_notice',
            RecoveryNoticePurposeContract::consentPurposeContract(),
        );
    }
}
