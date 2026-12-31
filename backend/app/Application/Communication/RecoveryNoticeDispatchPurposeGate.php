<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Checks the registered purpose classification and independent basis before Recovery Notice dispatch. */
final class RecoveryNoticeDispatchPurposeGate
{
    public static function assertEligible(
        string $purpose,
        NotificationConsentPurposeContract $contract,
    ): void {
        if ($purpose !== RecoveryNoticePurposeContract::PURPOSE
            || $contract->purpose !== RecoveryNoticePurposeContract::PURPOSE
            || $contract->consentRequired !== RecoveryNoticePurposeContract::CONSENT_REQUIRED
            || $contract->contractReference !== RecoveryNoticePurposeContract::CONSENT_CONTRACT_REFERENCE
            || $contract->independentBasisReference !== RecoveryNoticePurposeContract::BASIS_IDENTITY
            || RecoveryNoticePurposeContract::REQUIRED !== true
            || RecoveryNoticePurposeContract::INDEPENDENT_BASIS_REQUIRED !== true
            || RecoveryNoticePurposeContract::ORDINARY_PREFERENCES_MAY_SUPPRESS !== false
            || RecoveryNoticePurposeContract::RECIPIENT_BINDING !== 'affected_account') {
            throw new InvalidArgumentException('Recovery Notice purpose governance is unavailable.');
        }
    }
}
