<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessLifecycleCascade;
use App\Domain\BusinessIdentity\BusinessLifecycleEntityVersion;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BusinessLifecycleCascadeTest extends TestCase
{
    private function id(): CanonicalIdentifier
    {
        return CanonicalIdentifier::generate();
    }

    private function parent(BusinessState $state = BusinessState::Active, int $version = 4, ?CanonicalIdentifier $operation = null): BusinessLifecycleEntityVersion
    {
        return new BusinessLifecycleEntityVersion($this->id(), BusinessKind::Organization, $state, $version, null, $operation);
    }

    private function child(
        CanonicalIdentifier $parent,
        BusinessState $state,
        int $version = 1,
        ?CanonicalIdentifier $operation = null,
        ?BusinessKind $kind = null,
    ): BusinessLifecycleEntityVersion {
        return new BusinessLifecycleEntityVersion($this->id(), $kind ?? BusinessKind::Shop, $state, $version, $parent, $operation);
    }

    #[Test]
    public function parent_suspension_changes_only_active_direct_children_and_snapshots_every_child(): void
    {
        $parent = $this->parent();
        $active = $this->child($parent->id, BusinessState::Active, 3);
        $suspended = $this->child($parent->id, BusinessState::Suspended, 7, null, BusinessKind::Distributor);
        $deactivated = $this->child($parent->id, BusinessState::Deactivated);
        $closed = $this->child($parent->id, BusinessState::Closed);
        $operation = $this->id();

        $plan = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$active, $suspended, $deactivated, $closed],
            BusinessState::Suspended,
            $operation,
            'actor:authorized-user',
            'Authorized parent suspension',
            'approval:configured-policy',
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );

        self::assertCount(2, $plan->transitions);
        self::assertSame(BusinessState::Active, $plan->transitions[0]->from);
        self::assertSame(BusinessState::Suspended, $plan->transitions[0]->to);
        self::assertSame($parent->id->value, $plan->snapshot->parentOrganizationId->value);
        self::assertCount(4, $plan->snapshot->children);
        self::assertTrue($plan->snapshot->children[0]->changedByOperation);
        self::assertFalse($plan->snapshot->children[1]->changedByOperation);
        self::assertFalse($plan->snapshot->children[2]->changedByOperation);
        self::assertFalse($plan->snapshot->children[3]->changedByOperation);
        self::assertSame(3, $plan->snapshot->children[0]->priorVersion);
        self::assertSame(4, $plan->snapshot->children[0]->appliedVersion);
    }

    #[Test]
    public function parent_deactivation_captures_active_and_suspended_prior_states_exactly(): void
    {
        $parent = $this->parent();
        $active = $this->child($parent->id, BusinessState::Active, 2);
        $suspended = $this->child($parent->id, BusinessState::Suspended, 9);
        $alreadyDeactivated = $this->child($parent->id, BusinessState::Deactivated, 5);
        $operation = $this->id();

        $plan = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$active, $suspended, $alreadyDeactivated],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );

        self::assertCount(3, $plan->transitions);
        self::assertSame(BusinessState::Deactivated, $plan->transitions[1]->to);
        self::assertSame(BusinessState::Active, $plan->snapshot->children[0]->priorState);
        self::assertSame(BusinessState::Suspended, $plan->snapshot->children[1]->priorState);
        self::assertFalse($plan->snapshot->children[2]->changedByOperation);
    }

    #[Test]
    public function restoration_returns_only_exact_causation_and_version_matches_to_their_recorded_states(): void
    {
        $parent = $this->parent();
        $active = $this->child($parent->id, BusinessState::Active, 2);
        $suspended = $this->child($parent->id, BusinessState::Suspended, 5);
        $operation = $this->id();
        $cascade = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$active, $suspended],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );
        $restoreOperation = $this->id();
        $restoredParent = new BusinessLifecycleEntityVersion(
            $parent->id,
            BusinessKind::Organization,
            BusinessState::Active,
            $parent->version + 2,
            null,
            $restoreOperation,
        );
        $currentActive = new BusinessLifecycleEntityVersion(
            $active->id,
            $active->kind,
            BusinessState::Deactivated,
            $active->version + 1,
            $parent->id,
            $operation,
        );
        $independentlyRestricted = new BusinessLifecycleEntityVersion(
            $suspended->id,
            $suspended->kind,
            BusinessState::Suspended,
            $suspended->version + 2,
            $parent->id,
            $this->id(),
        );

        $plan = BusinessLifecycleCascade::restoreChildren(
            $restoredParent,
            [$currentActive, $independentlyRestricted],
            $cascade->snapshot,
            $restoreOperation,
        );

        self::assertCount(1, $plan->transitions);
        self::assertSame(BusinessState::Active, $plan->transitions[0]->to);
        self::assertSame($active->id->value, $plan->transitions[0]->businessId->value);
        self::assertCount(1, $plan->preservedEntries);
        self::assertSame($suspended->id->value, $plan->preservedEntries[0]->businessId->value);
    }

    #[Test]
    public function a_deactivated_child_restores_to_its_preexisting_suspension_without_becoming_active(): void
    {
        $parent = $this->parent();
        $suspended = $this->child($parent->id, BusinessState::Suspended, 6);
        $operation = $this->id();
        $cascade = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$suspended],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );
        $restoreOperation = $this->id();
        $plan = BusinessLifecycleCascade::restoreChildren(
            new BusinessLifecycleEntityVersion(
                $parent->id,
                BusinessKind::Organization,
                BusinessState::Active,
                $parent->version + 2,
                null,
                $restoreOperation,
            ),
            [new BusinessLifecycleEntityVersion(
                $suspended->id,
                $suspended->kind,
                BusinessState::Deactivated,
                $suspended->version + 1,
                $parent->id,
                $operation,
            )],
            $cascade->snapshot,
            $restoreOperation,
        );

        self::assertCount(1, $plan->transitions);
        self::assertSame(BusinessState::Suspended, $plan->transitions[0]->to);
    }

    #[Test]
    public function wrong_parent_duplicate_children_and_missing_evidence_are_rejected(): void
    {
        $parent = $this->parent();
        $child = $this->child($parent->id, BusinessState::Active);
        $arguments = [
            $parent,
            [$child],
            BusinessState::Suspended,
            $this->id(),
            'actor:authorized-user',
            'Authorized parent suspension',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        ];

        try {
            BusinessLifecycleCascade::restrictChildren($parent, [$child, $child], ...array_slice($arguments, 2));
            self::fail('Duplicate child identity was accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            BusinessLifecycleCascade::restrictChildren($parent, [$this->child($this->id(), BusinessState::Active)], ...array_slice($arguments, 2));
            self::fail('A child from another Organization was accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $arguments[4] = '  ';
        try {
            BusinessLifecycleCascade::restrictChildren(...$arguments);
            self::fail('Missing actor evidence was accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }
}
