<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RetentionAnchor;
use App\Domain\DataGovernance\RetentionDeadlineCalculator;
use App\Domain\DataGovernance\RetentionMode;
use App\Domain\DataGovernance\RetentionPeriod;
use App\Domain\DataGovernance\RetentionPolicyBoundary;
use App\Domain\DataGovernance\RetentionPolicyDefinition;
use App\Domain\DataGovernance\RetentionTimeUnit;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyDeadlineBindingTest extends TestCase
{
    public function test_date_only_deadline_is_bound_to_exact_policy_version_and_boundary(): void
    {
        $definition = $this->definition();
        $deadline = RetentionDeadlineCalculator::forPolicyVersionFromBusinessDate(
            $definition,
            'policy-version:1',
            RetentionPolicyBoundary::MinimumPreservation,
            '2024-02-29',
        );

        self::assertSame($definition->definitionId, $deadline->definitionId);
        self::assertSame('foundation:audit_events', $deadline->logicalPolicyKey);
        self::assertSame('policy-version:1', $deadline->policyVersionReference);
        self::assertSame(RetentionPolicyBoundary::MinimumPreservation, $deadline->boundary);
        self::assertSame('2024-02-28T18:30:00.000000Z', $deadline->anchorAtUtc->format('Y-m-d\TH:i:s.u\Z'));
        self::assertSame('2025-02-27T18:30:00.000000Z', $deadline->deadlineAtUtc->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_named_boundary_selects_its_own_period_without_collapsing_minimum_and_maximum(): void
    {
        $deadline = RetentionDeadlineCalculator::forPolicyVersionFromInstant(
            $this->definition(),
            'policy-version:1',
            RetentionPolicyBoundary::MaximumRetention,
            new DateTimeImmutable('2024-03-01T12:00:00Z'),
        );

        self::assertSame(RetentionPolicyBoundary::MaximumRetention, $deadline->boundary);
        self::assertSame('2026-03-01T12:00:00.000000Z', $deadline->deadlineAtUtc->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_unknown_policy_version_and_unconfigured_boundary_are_rejected(): void
    {
        try {
            RetentionDeadlineCalculator::forPolicyVersionFromInstant(
                $this->definition(),
                'policy-version:stale',
                RetentionPolicyBoundary::MinimumPreservation,
                new DateTimeImmutable('2026-01-01T00:00:00Z'),
            );
            self::fail('A deadline for an unknown policy version was produced.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Retention deadline policy version is unavailable.', $exception->getMessage());
        }

        try {
            RetentionDeadlineCalculator::forPolicyVersionFromInstant(
                $this->definition(exportAvailability: null),
                'policy-version:1',
                RetentionPolicyBoundary::ExportAvailability,
                new DateTimeImmutable('2026-01-01T00:00:00Z'),
            );
            self::fail('A deadline for an unconfigured policy boundary was produced.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Retention deadline boundary is unavailable.', $exception->getMessage());
        }
    }

    private function definition(?RetentionPeriod $exportAvailability = new RetentionPeriod(7, RetentionTimeUnit::ElapsedDays)): RetentionPolicyDefinition
    {
        return new RetentionPolicyDefinition(
            CanonicalIdentifier::generate(), 'foundation', 'audit_events', 'purpose:audit', ['audit.events'],
            'context:foundation', 'authority:main_portal', RetentionAnchor::CreationOrRecording, null,
            RetentionMode::Finite,
            new RetentionPeriod(1, RetentionTimeUnit::CalendarYears),
            new RetentionPeriod(2, RetentionTimeUnit::CalendarYears),
            new RetentionPeriod(30, RetentionTimeUnit::ElapsedDays),
            $exportAvailability,
            null,
            null,
            ['instrument:audit-retention'],
            'action:governed_review',
            ['policy-version:1'],
        );
    }
}
