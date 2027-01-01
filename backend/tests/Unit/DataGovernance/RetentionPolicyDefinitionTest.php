<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RetentionAnchor;
use App\Domain\DataGovernance\RetentionMode;
use App\Domain\DataGovernance\RetentionPeriod;
use App\Domain\DataGovernance\RetentionPolicyDefinition;
use App\Domain\DataGovernance\RetentionTimeUnit;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyDefinitionTest extends TestCase
{
    public function test_finite_definition_preserves_explicit_anchor_duration_and_registered_references(): void
    {
        $definition = $this->definition();

        self::assertSame('foundation:audit_events', $definition->logicalKey());
        self::assertSame(['audit.events'], $definition->recordTypeIds);
        self::assertSame(RetentionAnchor::CreationOrRecording, $definition->anchor);
        self::assertSame(RetentionMode::Finite, $definition->mode);
        self::assertEquals(new RetentionPeriod(1, RetentionTimeUnit::CalendarYears), $definition->minimumPreservation);
        self::assertEquals(new RetentionPeriod(2, RetentionTimeUnit::CalendarYears), $definition->maximumRetention);
        self::assertEquals(new RetentionPeriod(30, RetentionTimeUnit::ElapsedDays), $definition->operationalAvailability);
        self::assertEquals(new RetentionPeriod(7, RetentionTimeUnit::ElapsedDays), $definition->exportAvailability);
    }

    public function test_business_lifetime_and_active_dependency_modes_remain_explicit(): void
    {
        foreach ([RetentionMode::BusinessContextLifetime, RetentionMode::ActivePurposeOrDependency] as $mode) {
            $definition = $this->definition(mode: $mode, minimumPreservation: null, maximumRetention: null);

            self::assertSame($mode, $definition->mode);
            self::assertNull($definition->minimumPreservation);
            self::assertNull($definition->maximumRetention);
        }
    }

    public function test_finite_mode_requires_a_distinct_preservation_or_retention_boundary(): void
    {
        try {
            $this->definition(minimumPreservation: null, maximumRetention: null);
            self::fail('A finite policy without a preservation boundary was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Retention policy definition metadata is unavailable.', $exception->getMessage());
        }
    }

    public function test_exceptional_indefinite_mode_requires_justification_and_periodic_review(): void
    {
        try {
            $this->definition(mode: RetentionMode::ExceptionalIndefinite, minimumPreservation: null,
                maximumRetention: null);
            self::fail('Exceptional indefinite retention without review was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Retention policy definition metadata is unavailable.', $exception->getMessage());
        }

        $definition = $this->definition(
            mode: RetentionMode::ExceptionalIndefinite,
            minimumPreservation: null,
            maximumRetention: null,
            reviewInterval: new RetentionPeriod(1, RetentionTimeUnit::CalendarYears),
            exceptionalIndefiniteJustificationReference: 'justification:approved-exception',
        );
        self::assertSame('justification:approved-exception', $definition->exceptionalIndefiniteJustificationReference);
        self::assertEquals(new RetentionPeriod(1, RetentionTimeUnit::CalendarYears), $definition->reviewInterval);
    }

    public function test_other_anchor_requires_its_registered_contract_reference(): void
    {
        try {
            $this->definition(anchor: RetentionAnchor::OtherApprovedEvent);
            self::fail('An unregistered custom retention anchor was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Retention policy definition metadata is unavailable.', $exception->getMessage());
        }

        $definition = $this->definition(
            anchor: RetentionAnchor::OtherApprovedEvent,
            approvedAnchorContractReference: 'anchor-contract:verified_completion_v1',
        );
        self::assertSame('anchor-contract:verified_completion_v1', $definition->approvedAnchorContractReference);
    }

    public function test_invalid_identity_applicability_or_duplicate_references_are_rejected(): void
    {
        foreach ([
            ['namespace' => ''],
            ['code' => 'Bad Code'],
            ['purposeReference' => 'unregistered'],
            ['recordTypeIds' => []],
            ['recordTypeIds' => ['audit.events', 'audit.events']],
            ['recordTypeIds' => ['audit.events' => 'audit.events']],
            ['legalBasisReferences' => []],
            ['legalBasisReferences' => ['instrument:1', 'instrument:1']],
            ['versionReferences' => []],
            ['versionReferences' => ['policy-version:1', 'policy-version:1']],
        ] as $overrides) {
            try {
                $this->definition(...$overrides);
                self::fail('Invalid retention policy definition metadata was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Retention policy definition metadata is unavailable.', $exception->getMessage());
            }
        }
    }

    private function definition(
        string $namespace = 'foundation',
        string $code = 'audit_events',
        string $purposeReference = 'purpose:audit',
        array $recordTypeIds = ['audit.events'],
        RetentionAnchor $anchor = RetentionAnchor::CreationOrRecording,
        ?string $approvedAnchorContractReference = null,
        RetentionMode $mode = RetentionMode::Finite,
        ?RetentionPeriod $minimumPreservation = new RetentionPeriod(1, RetentionTimeUnit::CalendarYears),
        ?RetentionPeriod $maximumRetention = new RetentionPeriod(2, RetentionTimeUnit::CalendarYears),
        ?RetentionPeriod $operationalAvailability = new RetentionPeriod(30, RetentionTimeUnit::ElapsedDays),
        ?RetentionPeriod $exportAvailability = new RetentionPeriod(7, RetentionTimeUnit::ElapsedDays),
        ?RetentionPeriod $reviewInterval = null,
        ?string $exceptionalIndefiniteJustificationReference = null,
        array $legalBasisReferences = ['instrument:audit-retention'],
        array $versionReferences = ['policy-version:1'],
    ): RetentionPolicyDefinition {
        return new RetentionPolicyDefinition(
            CanonicalIdentifier::generate(), $namespace, $code, $purposeReference, $recordTypeIds,
            'context:foundation', 'authority:main_portal', $anchor, $approvedAnchorContractReference,
            $mode, $minimumPreservation, $maximumRetention, $operationalAvailability, $exportAvailability,
            $reviewInterval, $exceptionalIndefiniteJustificationReference, $legalBasisReferences,
            'action:governed_review', $versionReferences,
        );
    }
}
