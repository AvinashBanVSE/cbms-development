<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RetentionAnchor;
use App\Domain\DataGovernance\RetentionMode;
use App\Domain\DataGovernance\RetentionPeriod;
use App\Domain\DataGovernance\RetentionPolicyApplicabilityResolver;
use App\Domain\DataGovernance\RetentionPolicyDefinition;
use App\Domain\DataGovernance\RetentionPolicyResolution;
use App\Domain\DataGovernance\RetentionPolicyResolutionOutcome;
use App\Domain\DataGovernance\RetentionTimeUnit;
use App\Shared\Identity\CanonicalIdentifier;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyApplicabilityResolverTest extends TestCase
{
    public function test_only_exact_context_and_record_type_matches_are_returned(): void
    {
        $applicable = $this->definition('foundation', 'audit_events', 'context:organization-1', ['audit.events']);
        $wrongContext = $this->definition('foundation', 'other', 'context:organization-2', ['audit.events']);
        $wrongType = $this->definition('foundation', 'diagnostic', 'context:organization-1', ['diagnostic.events']);

        $resolution = RetentionPolicyApplicabilityResolver::resolve(
            'context:organization-1', 'audit.events', [$wrongContext, $wrongType, $applicable],
        );

        self::assertSame(RetentionPolicyResolutionOutcome::Resolved, $resolution->outcome);
        self::assertSame([$applicable], $resolution->definitions);
    }

    public function test_independent_logical_policies_are_retained_in_deterministic_key_order(): void
    {
        $second = $this->definition('foundation', 'security_events', 'context:foundation', ['security.events']);
        $first = $this->definition('legal', 'audit_events', 'context:foundation', ['security.events']);

        $resolution = RetentionPolicyApplicabilityResolver::resolve(
            'context:foundation', 'security.events', [$second, $first],
        );

        self::assertSame(RetentionPolicyResolutionOutcome::Resolved, $resolution->outcome);
        self::assertSame(['foundation:security_events', 'legal:audit_events'], array_map(
            static fn (RetentionPolicyDefinition $definition): string => $definition->logicalKey(),
            $resolution->definitions,
        ));
    }

    public function test_duplicate_applicable_logical_policy_is_a_conflict_without_precedence(): void
    {
        $first = $this->definition('foundation', 'audit_events', 'context:foundation', ['audit.events']);
        $duplicate = $this->definition('foundation', 'audit_events', 'context:foundation', ['audit.events']);

        $resolution = RetentionPolicyApplicabilityResolver::resolve(
            'context:foundation', 'audit.events', [$first, $duplicate],
        );

        self::assertSame(RetentionPolicyResolutionOutcome::PolicyConflict, $resolution->outcome);
        self::assertSame([], $resolution->definitions);
    }

    public function test_duplicate_stable_definition_identity_is_a_conflict_even_under_another_logical_key(): void
    {
        $first = $this->definition('foundation', 'audit_events', 'context:foundation', ['audit.events']);
        $sameIdDifferentPolicy = new RetentionPolicyDefinition(
            $first->definitionId, 'legal', 'audit_events', 'purpose:legal_preservation', ['audit.events'],
            'context:foundation', 'authority:main_portal', RetentionAnchor::CreationOrRecording, null,
            RetentionMode::Finite, new RetentionPeriod(3, RetentionTimeUnit::CalendarYears), null,
            null, null, null, null, ['legal:instrument-1'], 'action:governed_review', ['policy-version:legal-1'],
        );

        $resolution = RetentionPolicyApplicabilityResolver::resolve(
            'context:foundation', 'audit.events', [$first, $sameIdDifferentPolicy],
        );
        self::assertSame(RetentionPolicyResolutionOutcome::PolicyConflict, $resolution->outcome);
        self::assertSame([], $resolution->definitions);
        self::assertSame(
            RetentionPolicyResolutionOutcome::PolicyConflict,
            RetentionPolicyResolution::resolved([$first, $sameIdDifferentPolicy])->outcome,
        );
    }

    public function test_public_resolution_factory_sorts_independent_definitions_and_detects_duplicate_keys(): void
    {
        $second = $this->definition('foundation', 'security_events', 'context:foundation', ['security.events']);
        $first = $this->definition('legal', 'audit_events', 'context:foundation', ['security.events']);
        $resolution = RetentionPolicyResolution::resolved([$second, $first]);

        self::assertSame(['foundation:security_events', 'legal:audit_events'], array_map(
            static fn (RetentionPolicyDefinition $definition): string => $definition->logicalKey(),
            $resolution->definitions,
        ));

        $duplicate = RetentionPolicyResolution::resolved([$first, $first]);
        self::assertSame(RetentionPolicyResolutionOutcome::PolicyConflict, $duplicate->outcome);
        self::assertSame([], $duplicate->definitions);
    }

    public function test_missing_or_malformed_inventory_remains_non_destructive(): void
    {
        $missing = RetentionPolicyApplicabilityResolver::resolve('context:foundation', 'audit.events', []);
        $malformedInventory = RetentionPolicyApplicabilityResolver::resolve(
            'context:foundation', 'audit.events', ['unknown-policy'],
        );
        $malformedContext = RetentionPolicyApplicabilityResolver::resolve('not-a-reference', 'audit.events', []);

        self::assertSame(RetentionPolicyResolutionOutcome::NoMatch, $missing->outcome);
        self::assertSame(RetentionPolicyResolutionOutcome::Indeterminate, $malformedInventory->outcome);
        self::assertSame(RetentionPolicyResolutionOutcome::Indeterminate, $malformedContext->outcome);
        self::assertSame([], $malformedInventory->definitions);
    }

    /** @param list<string> $recordTypeIds */
    private function definition(string $namespace, string $code, string $context, array $recordTypeIds): RetentionPolicyDefinition
    {
        return new RetentionPolicyDefinition(
            CanonicalIdentifier::generate(), $namespace, $code, 'purpose:governed_retention', $recordTypeIds,
            $context, 'authority:main_portal', RetentionAnchor::CreationOrRecording, null,
            RetentionMode::Finite, new RetentionPeriod(1, RetentionTimeUnit::ElapsedDays), null,
            null, null, null, null, ['instrument:governed-retention'], 'action:governed_review', ['policy-version:1'],
        );
    }
}
