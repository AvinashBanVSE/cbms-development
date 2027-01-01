<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessLifecycleEntityVersion;
use App\Domain\BusinessIdentity\BusinessLifecycleProviderPolicy;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BusinessLifecycleProviderPolicyTest extends TestCase
{
    private function id(): CanonicalIdentifier
    {
        return CanonicalIdentifier::generate();
    }

    #[Test]
    public function provider_transition_is_version_bound_and_has_no_customer_causation(): void
    {
        $operation = $this->id();
        $priorOperation = $this->id();
        $provider = new BusinessLifecycleEntityVersion(
            $this->id(), BusinessKind::Provider, BusinessState::Active, 5, null, $priorOperation,
        );
        $at = new DateTimeImmutable('2026-12-31T14:00:00Z');
        $plan = BusinessLifecycleProviderPolicy::transition(
            $provider,
            BusinessState::Suspended,
            $operation,
            'actor:authorized-provider-manager',
            'Suspend exact Provider',
            'approval:provider-suspension',
            $at,
        );

        self::assertSame($provider->id->value, $plan->transition->businessId->value);
        self::assertSame(BusinessKind::Provider, $plan->transition->kind);
        self::assertSame(BusinessState::Active, $plan->transition->from);
        self::assertSame(BusinessState::Suspended, $plan->transition->to);
        self::assertSame(5, $plan->transition->expectedVersion);
        self::assertSame($priorOperation->value, $plan->expectedLifecycleOperationId?->value);
        self::assertNull($plan->transition->parentCausationOperationId);
        self::assertSame($at, $plan->effectiveAt);
    }

    #[Test]
    public function provider_policy_rejects_other_entities_terminal_replay_and_missing_evidence(): void
    {
        $at = new DateTimeImmutable('2026-12-31T14:00:00Z');
        $cases = [
            [new BusinessLifecycleEntityVersion($this->id(), BusinessKind::Organization, BusinessState::Active, 2), BusinessState::Suspended, 'actor:manager', 'Reason'],
            [new BusinessLifecycleEntityVersion($this->id(), BusinessKind::Provider, BusinessState::Closed, 3), BusinessState::Active, 'actor:manager', 'Reason'],
            [new BusinessLifecycleEntityVersion($this->id(), BusinessKind::Provider, BusinessState::Active, 2), BusinessState::Suspended, ' ', 'Reason'],
            [new BusinessLifecycleEntityVersion($this->id(), BusinessKind::Provider, BusinessState::Active, 2), BusinessState::Suspended, 'actor:manager', ' '],
        ];
        foreach ($cases as [$provider, $next, $actor, $reason]) {
            try {
                BusinessLifecycleProviderPolicy::transition($provider, $next, $this->id(), $actor, $reason, null, $at);
                self::fail('An invalid Provider lifecycle transition was planned.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
        $operation = $this->id();
        $replayed = new BusinessLifecycleEntityVersion(
            $this->id(), BusinessKind::Provider, BusinessState::Active, 2, null, $operation,
        );
        try {
            BusinessLifecycleProviderPolicy::transition($replayed, BusinessState::Suspended, $operation,
                'actor:manager', 'Reason', null, $at);
            self::fail('A reused Provider lifecycle operation ID was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }
    }
}
