<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\RecoveryNoticeAttemptState;
use PHPUnit\Framework\TestCase;

final class RecoveryNoticeAttemptStateTest extends TestCase
{
    public function test_provider_evidence_can_reconcile_a_dispatching_attempt_after_worker_interruption(): void
    {
        self::assertTrue(RecoveryNoticeAttemptState::Dispatching->allowsProviderEvidenceReconciliation());
        self::assertTrue(RecoveryNoticeAttemptState::AwaitingEvidence->allowsProviderEvidenceReconciliation());
        self::assertFalse(RecoveryNoticeAttemptState::Prepared->allowsProviderEvidenceReconciliation());
        self::assertFalse(RecoveryNoticeAttemptState::Closed->allowsProviderEvidenceReconciliation());
        self::assertFalse(RecoveryNoticeAttemptState::Cancelled->allowsProviderEvidenceReconciliation());
    }
}
