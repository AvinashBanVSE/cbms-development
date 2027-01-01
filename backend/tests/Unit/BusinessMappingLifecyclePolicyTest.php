<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessState;
use App\Domain\BusinessRelationships\BusinessMappingAction;
use App\Domain\BusinessRelationships\BusinessMappingActor;
use App\Domain\BusinessRelationships\BusinessMappingEndpoint;
use App\Domain\BusinessRelationships\BusinessMappingLifecyclePolicy;
use App\Domain\BusinessRelationships\BusinessMappingPair;
use App\Domain\BusinessRelationships\BusinessMappingRecord;
use App\Domain\BusinessRelationships\BusinessMappingState;
use App\Domain\BusinessRelationships\BusinessMappingTransitionPlan;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BusinessMappingLifecyclePolicyTest extends TestCase
{
    private function id(): CanonicalIdentifier
    {
        return CanonicalIdentifier::generate();
    }

    /** @return array{BusinessMappingPair, BusinessMappingEndpoint, BusinessMappingEndpoint} */
    private function endpoints(
        BusinessState $distributorState = BusinessState::Active,
        BusinessState $shopState = BusinessState::Active,
        bool $distributorEligible = true,
        bool $shopEligible = true,
    ): array {
        $distributorId = $this->id();
        $shopId = $this->id();

        return [
            BusinessMappingPair::from($distributorId, BusinessKind::Distributor, $shopId, BusinessKind::Shop),
            new BusinessMappingEndpoint($distributorId, BusinessKind::Distributor, $distributorState, $distributorEligible, 4),
            new BusinessMappingEndpoint($shopId, BusinessKind::Shop, $shopState, $shopEligible, 7),
        ];
    }

    private function mapping(
        BusinessMappingPair $pair,
        BusinessMappingState $state = BusinessMappingState::Pending,
        ?CanonicalIdentifier $initiator = null,
        ?DateTimeImmutable $expiresAt = null,
        int $version = 1,
    ): BusinessMappingRecord {
        $initiator ??= $pair->distributorId;
        $recipient = $initiator->value === $pair->distributorId->value ? $pair->shopId : $pair->distributorId;

        return new BusinessMappingRecord(
            $this->id(),
            $pair,
            $initiator,
            $recipient,
            $state,
            $expiresAt ?? new DateTimeImmutable('2026-12-31T12:00:00Z'),
            $version,
        );
    }

    private function decide(
        BusinessMappingRecord $mapping,
        BusinessMappingAction $action,
        BusinessMappingActor $actor,
        BusinessMappingEndpoint $distributor,
        BusinessMappingEndpoint $shop,
        string $now = '2026-12-31T11:59:59Z',
    ): BusinessMappingTransitionPlan {
        return BusinessMappingLifecyclePolicy::decide(
            $mapping,
            $action,
            $actor,
            $distributor,
            $shop,
            new DateTimeImmutable($now),
            $this->id(),
            'Authorized mapping lifecycle operation',
        );
    }

    public function test_exact_seven_states_and_pair_blocking_rules(): void
    {
        self::assertCount(7, BusinessMappingState::cases());
        foreach ([BusinessMappingState::Pending, BusinessMappingState::Active, BusinessMappingState::Deactivated] as $state) {
            self::assertTrue(BusinessMappingLifecyclePolicy::blocksNewRequest([$state]));
        }
        foreach ([BusinessMappingState::Rejected, BusinessMappingState::Withdrawn, BusinessMappingState::Expired, BusinessMappingState::Terminated] as $state) {
            self::assertFalse(BusinessMappingLifecyclePolicy::blocksNewRequest([$state]));
        }
        self::assertTrue(BusinessMappingState::Terminated->isFinal());
        self::assertTrue(BusinessMappingState::Rejected->isFinal());
        self::assertFalse(BusinessMappingState::Deactivated->isFinal());
    }

    public function test_initiation_creates_a_new_pending_record_with_exact_recipient_and_fixed_expiry(): void
    {
        [, $distributor, $shop] = $this->endpoints();
        $now = new DateTimeImmutable('2026-12-31T11:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-07T11:00:00Z');
        $plan = BusinessMappingLifecyclePolicy::initiate(
            $shop,
            $distributor,
            [BusinessMappingState::Rejected],
            $now,
            $expiresAt,
            $this->id(),
            $this->id(),
            'actor:eligible-shop-user',
            'Request a new independent mapping',
        );

        self::assertSame(BusinessMappingState::Pending, $plan->mapping->state);
        self::assertSame($shop->id->value, $plan->mapping->initiatorId->value);
        self::assertSame($distributor->id->value, $plan->mapping->recipientId->value);
        self::assertSame($expiresAt, $plan->mapping->expiresAt);
        self::assertSame(1, $plan->mapping->version);
    }

    public function test_initiation_fails_closed_for_duplicates_inactive_or_ineligible_pairs_and_invalid_expiry(): void
    {
        [, $distributor, $shop] = $this->endpoints();
        $cases = [
            [[$distributor, $shop, [BusinessMappingState::Pending], new DateTimeImmutable('2027-01-07T11:00:00Z')]],
            [[$distributor, $shop, [BusinessMappingState::Active], new DateTimeImmutable('2027-01-07T11:00:00Z')]],
            [[$distributor, $shop, [BusinessMappingState::Deactivated], new DateTimeImmutable('2027-01-07T11:00:00Z')]],
        ];
        foreach ($cases as [$arguments]) {
            try {
                BusinessMappingLifecyclePolicy::initiate(
                    $arguments[0],
                    $arguments[1],
                    $arguments[2],
                    new DateTimeImmutable('2026-12-31T11:00:00Z'),
                    $arguments[3],
                    $this->id(),
                    $this->id(),
                    'actor:eligible-user',
                    'Independent request',
                );
                self::fail('Existing live pair was accepted for another request.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }

        foreach ([
            $this->endpoints(BusinessState::Suspended, BusinessState::Active),
            $this->endpoints(BusinessState::Active, BusinessState::Active, true, false),
        ] as [, $inactiveDistributor, $ineligibleShop]) {
            try {
                BusinessMappingLifecyclePolicy::initiate(
                    $inactiveDistributor,
                    $ineligibleShop,
                    [],
                    new DateTimeImmutable('2026-12-31T11:00:00Z'),
                    new DateTimeImmutable('2027-01-07T11:00:00Z'),
                    $this->id(),
                    $this->id(),
                    'actor:eligible-user',
                    'Independent request',
                );
                self::fail('Inactive or ineligible endpoint was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }

        try {
            BusinessMappingLifecyclePolicy::initiate(
                $distributor,
                $shop,
                [],
                new DateTimeImmutable('2026-12-31T11:00:00Z'),
                new DateTimeImmutable('2026-12-31T11:00:00Z'),
                $this->id(),
                $this->id(),
                'actor:eligible-user',
                'Independent request',
            );
            self::fail('Request expiry was not after creation.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }
    }

    public function test_mapping_actor_and_reason_evidence_respects_persisted_character_bounds(): void
    {
        [, $distributor, $shop] = $this->endpoints();
        $now = new DateTimeImmutable('2026-12-31T11:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-07T11:00:00Z');

        foreach ([
            ['actor:'.str_repeat('a', 147), 'Valid reason'],
            ['actor:valid', str_repeat('r', 501)],
        ] as [$actorReference, $reason]) {
            try {
                BusinessMappingLifecyclePolicy::initiate(
                    $distributor,
                    $shop,
                    [],
                    $now,
                    $expiresAt,
                    $this->id(),
                    $this->id(),
                    $actorReference,
                    $reason,
                );
                self::fail('Oversized mapping evidence was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }

        $mapping = $this->mapping(BusinessMappingPair::from(
            $distributor->id,
            BusinessKind::Distributor,
            $shop->id,
            BusinessKind::Shop,
        ));
        $this->expectException(InvalidArgumentException::class);
        BusinessMappingLifecyclePolicy::decide(
            $mapping,
            BusinessMappingAction::Withdraw,
            BusinessMappingActor::business($mapping->initiatorId, 'actor:initiator'),
            $distributor,
            $shop,
            $now,
            $this->id(),
            str_repeat('r', 501),
        );
    }

    public function test_pair_identity_is_direction_independent_and_rejects_wrong_endpoint_types(): void
    {
        $distributor = $this->id();
        $shop = $this->id();
        $forward = BusinessMappingPair::from($distributor, BusinessKind::Distributor, $shop, BusinessKind::Shop);
        $reverse = BusinessMappingPair::from($shop, BusinessKind::Shop, $distributor, BusinessKind::Distributor);
        self::assertTrue($forward->sameAs($reverse));

        $this->expectException(InvalidArgumentException::class);
        BusinessMappingPair::from($this->id(), BusinessKind::Shop, $this->id(), BusinessKind::Shop);
    }

    public function test_only_exact_recipient_can_accept_before_fixed_expiry_with_both_active_eligible_endpoints(): void
    {
        [$pair, $distributor, $shop] = $this->endpoints();
        $mapping = $this->mapping($pair);
        $plan = $this->decide(
            $mapping,
            BusinessMappingAction::Accept,
            BusinessMappingActor::business($mapping->recipientId, 'actor:recipient'),
            $distributor,
            $shop,
        );
        self::assertSame(BusinessMappingState::Active, $plan->to);
        self::assertSame($mapping->version, $plan->expectedVersion);
        self::assertSame($mapping->id->value, $plan->mappingId->value);
    }

    public function test_acceptance_is_denied_at_expiry_for_an_inactive_or_ineligible_endpoint(): void
    {
        [$pair, $distributor, $shop] = $this->endpoints();
        $mapping = $this->mapping($pair);
        try {
            $this->decide(
                $mapping,
                BusinessMappingAction::Accept,
                BusinessMappingActor::business($mapping->recipientId, 'actor:recipient'),
                $distributor,
                $shop,
                '2026-12-31T12:00:00Z',
            );
            self::fail('Acceptance at the expiry instant was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        [$pair, $distributor, $shop] = $this->endpoints(BusinessState::Active, BusinessState::Active, true, false);
        $mapping = $this->mapping($pair);
        try {
            $this->decide($mapping, BusinessMappingAction::Accept,
                BusinessMappingActor::business($mapping->recipientId, 'actor:recipient'), $distributor, $shop);
            self::fail('Ineligible endpoint was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        [$pair, $distributor, $shop] = $this->endpoints(BusinessState::Active, BusinessState::Suspended);
        $mapping = $this->mapping($pair);
        try {
            $this->decide($mapping, BusinessMappingAction::Accept,
                BusinessMappingActor::business($mapping->recipientId, 'actor:recipient'), $distributor, $shop);
            self::fail('Inactive endpoint was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }
    }

    public function test_recipient_rejects_and_initiator_withdraws_while_system_expires_at_deadline(): void
    {
        [$pair, $distributor, $shop] = $this->endpoints(BusinessState::Suspended, BusinessState::Active);
        $mapping = $this->mapping($pair);
        self::assertSame(BusinessMappingState::Rejected, $this->decide(
            $mapping,
            BusinessMappingAction::Reject,
            BusinessMappingActor::business($mapping->recipientId, 'actor:recipient'),
            $distributor,
            $shop,
        )->to);
        self::assertSame(BusinessMappingState::Withdrawn, $this->decide(
            $mapping,
            BusinessMappingAction::Withdraw,
            BusinessMappingActor::business($mapping->initiatorId, 'actor:initiator'),
            $distributor,
            $shop,
        )->to);
        self::assertSame(BusinessMappingState::Expired, $this->decide(
            $mapping,
            BusinessMappingAction::Expire,
            BusinessMappingActor::system('system:expiry'),
            $distributor,
            $shop,
            '2026-12-31T12:00:00Z',
        )->to);
    }

    public function test_endpoint_lifecycle_only_deactivates_active_mapping_and_current_eligibility_restores_it(): void
    {
        [$pair, $distributor, $shop] = $this->endpoints(BusinessState::Deactivated, BusinessState::Active);
        $active = $this->mapping($pair, BusinessMappingState::Active);
        self::assertSame(BusinessMappingState::Deactivated, $this->decide(
            $active,
            BusinessMappingAction::Deactivate,
            BusinessMappingActor::system('system:endpoint-lifecycle'),
            $distributor,
            $shop,
        )->to);

        [$pair, $distributor, $shop] = $this->endpoints();
        $deactivated = $this->mapping($pair, BusinessMappingState::Deactivated);
        self::assertSame(BusinessMappingState::Active, $this->decide(
            $deactivated,
            BusinessMappingAction::Reactivate,
            BusinessMappingActor::system('system:endpoint-lifecycle'),
            $distributor,
            $shop,
        )->to);
    }

    public function test_termination_is_available_to_either_related_business_for_active_or_deactivated_only(): void
    {
        [$pair, $distributor, $shop] = $this->endpoints();
        $active = $this->mapping($pair, BusinessMappingState::Active);
        self::assertSame(BusinessMappingState::Terminated, $this->decide(
            $active,
            BusinessMappingAction::Terminate,
            BusinessMappingActor::business($pair->shopId, 'actor:shop'),
            $distributor,
            $shop,
        )->to);

        $deactivated = $this->mapping($pair, BusinessMappingState::Deactivated);
        self::assertSame(BusinessMappingState::Terminated, $this->decide(
            $deactivated,
            BusinessMappingAction::Terminate,
            BusinessMappingActor::business($pair->distributorId, 'actor:distributor'),
            $distributor,
            $shop,
        )->to);
    }

    public function test_wrong_human_actor_and_final_record_reactivation_are_denied(): void
    {
        [$pair, $distributor, $shop] = $this->endpoints();
        $pending = $this->mapping($pair);
        try {
            $this->decide($pending, BusinessMappingAction::Accept,
                BusinessMappingActor::business($pending->initiatorId, 'actor:initiator'), $distributor, $shop);
            self::fail('Initiator accepted its own request.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        $terminated = $this->mapping($pair, BusinessMappingState::Terminated);
        try {
            $this->decide($terminated, BusinessMappingAction::Reactivate,
                BusinessMappingActor::system('system:endpoint-lifecycle'), $distributor, $shop);
            self::fail('Terminated mapping was reactivated.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }
    }
}
