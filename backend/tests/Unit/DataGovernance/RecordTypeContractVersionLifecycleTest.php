<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RecordTypeContractVersionEvidence;
use App\Domain\DataGovernance\RecordTypeContractVersionLifecycle;
use App\Domain\DataGovernance\RecordTypeContractVersionState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecordTypeContractVersionLifecycleTest extends TestCase
{
    public function test_draft_contract_version_can_publish_after_bound_validation_and_compatibility_review(): void
    {
        $id = CanonicalIdentifier::generate();
        $plan = RecordTypeContractVersionLifecycle::planTransition(
            $id,
            RecordTypeContractVersionState::Draft,
            RecordTypeContractVersionState::Published,
            $this->evidence($id, RecordTypeContractVersionState::Draft, RecordTypeContractVersionState::Published,
                true, true, true, true),
        );

        self::assertSame($id, $plan->versionId);
        self::assertSame(RecordTypeContractVersionState::Published, $plan->to);
        self::assertSame('context:record-types', $plan->contextReference);
        self::assertSame('audit:record-type-contract-version', $plan->mandatoryAuditEvidenceReference);
    }

    public function test_draft_contract_version_can_be_discarded_but_published_or_discarded_versions_cannot_transition(): void
    {
        $id = CanonicalIdentifier::generate();
        $plan = RecordTypeContractVersionLifecycle::planTransition(
            $id,
            RecordTypeContractVersionState::Draft,
            RecordTypeContractVersionState::Discarded,
            $this->evidence($id, RecordTypeContractVersionState::Draft, RecordTypeContractVersionState::Discarded, true),
        );
        self::assertSame(RecordTypeContractVersionState::Discarded, $plan->to);

        foreach ([RecordTypeContractVersionState::Published, RecordTypeContractVersionState::Discarded] as $from) {
            $id = CanonicalIdentifier::generate();
            $to = RecordTypeContractVersionState::Draft;
            try {
                RecordTypeContractVersionLifecycle::planTransition(
                    $id, $from, $to, $this->evidence($id, $from, $to, true),
                );
                self::fail('A terminal contract version transitioned.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Record type contract version transition is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_publication_requires_all_bound_preconditions_and_exact_version_evidence(): void
    {
        $id = CanonicalIdentifier::generate();
        $from = RecordTypeContractVersionState::Draft;
        $to = RecordTypeContractVersionState::Published;
        foreach ([
            $this->evidence($id, $from, $to, true, true, null, true),
            $this->evidence($id, $from, $to, true, true, true, null),
            $this->evidence(CanonicalIdentifier::generate(), $from, $to, true, true, true, true),
        ] as $evidence) {
            try {
                RecordTypeContractVersionLifecycle::planTransition($id, $from, $to, $evidence);
                self::fail('Unverified or mismatched contract version publication was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Record type contract version transition is not eligible.', $exception->getMessage());
            }
        }
    }

    private function evidence(
        CanonicalIdentifier $id,
        RecordTypeContractVersionState $from,
        RecordTypeContractVersionState $to,
        ?bool $authorized,
        ?bool $semanticValidationComplete = null,
        ?bool $impactCompatibilityReviewed = null,
        ?bool $parentEligible = null,
    ): RecordTypeContractVersionEvidence {
        return new RecordTypeContractVersionEvidence(
            $id,
            'context:record-types',
            'actor:owner-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'reason:record-type-contract-version',
            CanonicalIdentifier::generate(),
            'approval:record-type-contract-version',
            'audit:record-type-contract-version',
            $from,
            $to,
            $authorized,
            $semanticValidationComplete,
            $impactCompatibilityReviewed,
            $parentEligible,
        );
    }
}
