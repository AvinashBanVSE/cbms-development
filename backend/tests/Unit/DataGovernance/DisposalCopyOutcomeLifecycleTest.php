<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\DisposalCopyOutcomeEvidence;
use App\Domain\DataGovernance\DisposalCopyOutcomeLifecycle;
use App\Domain\DataGovernance\DisposalOutcome;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DisposalCopyOutcomeLifecycleTest extends TestCase
{
    public function test_first_copy_outcome_is_immutable_and_scoped_to_the_selected_version(): void
    {
        $outcome = $this->evidence(DisposalOutcome::OPERATIONALLY_REMOVED);

        self::assertTrue(DisposalCopyOutcomeLifecycle::canRecordAfter(null, $outcome));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $outcome->fingerprint());
        self::assertSame('record:target-1', $outcome->targetReference);
        self::assertSame(4, $outcome->selectedTargetVersion);
        self::assertSame('storage-copy:primary-v4', $outcome->copyReference);
        self::assertSame(DisposalOutcome::OPERATIONALLY_REMOVED, $outcome->outcome);
    }

    public function test_uncertain_outcome_requires_linked_reconciliation_before_a_following_result(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $uncertain = $this->evidence(DisposalOutcome::AWAITING_EXTERNAL_VERIFICATION, operationId: $operationId);
        $unreconciled = $this->evidence(
            DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE,
            predecessorFingerprint: $uncertain->fingerprint(),
            verificationEvidenceReference: 'evidence:copy-verified-2',
            verifiedAt: new DateTimeImmutable('2026-01-03T02:00:00Z'),
            operationId: $operationId,
        );
        $reconciled = $this->evidence(
            DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE,
            predecessorFingerprint: $uncertain->fingerprint(),
            reconciliationEvidenceReference: 'evidence:provider-reconciliation-2',
            verificationEvidenceReference: 'evidence:copy-verified-2',
            verifiedAt: new DateTimeImmutable('2026-01-03T02:00:00Z'),
            operationId: $operationId,
        );

        self::assertFalse(DisposalCopyOutcomeLifecycle::canRecordAfter($uncertain, $unreconciled));
        self::assertTrue(DisposalCopyOutcomeLifecycle::canRecordAfter($uncertain, $reconciled));
    }

    public function test_changed_copy_or_version_and_followup_after_verified_disposal_are_rejected(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $previous = $this->evidence(DisposalOutcome::OPERATIONALLY_REMOVED, operationId: $operationId);
        $changedVersion = $this->evidence(
            DisposalOutcome::AWAITING_EXTERNAL_VERIFICATION,
            targetVersion: 5,
            predecessorFingerprint: $previous->fingerprint(),
            operationId: $operationId,
        );
        $changedCopy = $this->evidence(
            DisposalOutcome::AWAITING_EXTERNAL_VERIFICATION,
            copyReference: 'storage-copy:other-v4',
            predecessorFingerprint: $previous->fingerprint(),
            operationId: $operationId,
        );
        $verified = $this->evidence(
            DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE,
            predecessorFingerprint: $previous->fingerprint(),
            verificationEvidenceReference: 'evidence:copy-verified-2',
            verifiedAt: new DateTimeImmutable('2026-01-03T02:00:00Z'),
            operationId: $operationId,
        );

        self::assertFalse(DisposalCopyOutcomeLifecycle::canRecordAfter($previous, $changedVersion));
        self::assertFalse(DisposalCopyOutcomeLifecycle::canRecordAfter($previous, $changedCopy));
        self::assertFalse(DisposalCopyOutcomeLifecycle::canRecordAfter($verified, $previous));
    }

    public function test_verified_copy_outcome_requires_independent_verification_reference_and_timestamp(): void
    {
        try {
            $this->evidence(DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE);
            self::fail('Verified disposal without verification evidence was accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    private function evidence(
        DisposalOutcome $outcome,
        int $targetVersion = 4,
        string $copyReference = 'storage-copy:primary-v4',
        ?string $predecessorFingerprint = null,
        ?string $reconciliationEvidenceReference = null,
        ?string $verificationEvidenceReference = null,
        ?DateTimeImmutable $verifiedAt = null,
        ?CanonicalIdentifier $operationId = null,
    ): DisposalCopyOutcomeEvidence {
        return new DisposalCopyOutcomeEvidence(
            $operationId ?? CanonicalIdentifier::generate(),
            'record:target-1',
            $targetVersion,
            $copyReference,
            'registered.secure-disposal',
            new DateTimeImmutable('2026-01-03T00:00:00Z'),
            new DateTimeImmutable('2026-01-03T01:00:00Z'),
            $outcome,
            'evidence:outcome-1',
            $verificationEvidenceReference,
            $verifiedAt,
            $predecessorFingerprint,
            $reconciliationEvidenceReference,
        );
    }
}
