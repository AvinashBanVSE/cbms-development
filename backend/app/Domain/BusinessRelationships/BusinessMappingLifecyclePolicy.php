<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Evaluates only the normative mapping state, actor-endpoint and expiry rules. */
final class BusinessMappingLifecyclePolicy
{
    /** @param list<mixed> $existingPairStates */
    public static function initiate(
        BusinessMappingEndpoint $initiator,
        BusinessMappingEndpoint $recipient,
        array $existingPairStates,
        DateTimeImmutable $now,
        DateTimeImmutable $expiresAt,
        CanonicalIdentifier $mappingId,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
    ): BusinessMappingCreationPlan {
        $pair = BusinessMappingPair::from(
            $initiator->id,
            $initiator->kind,
            $recipient->id,
            $recipient->kind,
        );
        if ($initiator->state !== BusinessState::Active || $recipient->state !== BusinessState::Active ||
            ! $initiator->mappingEligible || ! $recipient->mappingEligible || $expiresAt <= $now ||
            trim($actorReference) === '' || mb_strlen($actorReference, 'UTF-8') > 150 ||
            trim($reason) === '' || mb_strlen($reason, 'UTF-8') > 500 ||
            BusinessMappingLifecyclePolicy::blocksNewRequest($existingPairStates)) {
            throw new InvalidArgumentException('Mapping request is unavailable for the exact current pair.');
        }

        return new BusinessMappingCreationPlan(
            new BusinessMappingRecord(
                $mappingId,
                $pair,
                $initiator->id,
                $recipient->id,
                BusinessMappingState::Pending,
                $expiresAt,
                1,
            ),
            $operationId,
            $actorReference,
            $reason,
            $now,
        );
    }

    public static function decide(
        BusinessMappingRecord $mapping,
        BusinessMappingAction $action,
        BusinessMappingActor $actor,
        BusinessMappingEndpoint $distributor,
        BusinessMappingEndpoint $shop,
        DateTimeImmutable $now,
        CanonicalIdentifier $operationId,
        string $reason,
        ?CanonicalIdentifier $parentCausationOperationId = null,
    ): BusinessMappingTransitionPlan {
        self::assertExactEndpoints($mapping, $distributor, $shop);
        if (trim($reason) === '' || mb_strlen($reason, 'UTF-8') > 500 || $operationId->value === '') {
            throw new InvalidArgumentException('Mapping transition evidence is incomplete.');
        }

        $next = match ($action) {
            BusinessMappingAction::Accept => self::accept($mapping, $actor, $distributor, $shop, $now),
            BusinessMappingAction::Reject => self::recipientDecision($mapping, $actor, BusinessMappingState::Rejected, $now),
            BusinessMappingAction::Withdraw => self::withdraw($mapping, $actor, $now),
            BusinessMappingAction::Expire => self::expire($mapping, $actor, $now),
            BusinessMappingAction::Deactivate => self::deactivate($mapping, $actor, $distributor, $shop),
            BusinessMappingAction::Reactivate => self::reactivate($mapping, $actor, $distributor, $shop),
            BusinessMappingAction::Terminate => self::terminate($mapping, $actor),
        };

        return new BusinessMappingTransitionPlan(
            $mapping->id,
            $mapping->state,
            $next,
            $mapping->version,
            $operationId,
            $actor->actorReference,
            $reason,
            $now,
            $parentCausationOperationId,
        );
    }

    /** @param list<mixed> $existingStates */
    public static function blocksNewRequest(array $existingStates): bool
    {
        foreach ($existingStates as $state) {
            if (! $state instanceof BusinessMappingState) {
                throw new InvalidArgumentException('Mapping pair state inventory is invalid.');
            }
            if ($state->blocksNewRequest()) {
                return true;
            }
        }

        return false;
    }

    private static function accept(
        BusinessMappingRecord $mapping,
        BusinessMappingActor $actor,
        BusinessMappingEndpoint $distributor,
        BusinessMappingEndpoint $shop,
        DateTimeImmutable $now,
    ): BusinessMappingState {
        self::recipientDecision($mapping, $actor, BusinessMappingState::Active, $now);
        if ($distributor->state !== BusinessState::Active || $shop->state !== BusinessState::Active ||
            ! $distributor->mappingEligible || ! $shop->mappingEligible) {
            throw new InvalidArgumentException('Current endpoint eligibility is required for acceptance.');
        }

        return BusinessMappingState::Active;
    }

    private static function recipientDecision(
        BusinessMappingRecord $mapping,
        BusinessMappingActor $actor,
        BusinessMappingState $next,
        DateTimeImmutable $now,
    ): BusinessMappingState {
        if ($mapping->state !== BusinessMappingState::Pending || $actor->isSystem() ||
            $actor->businessId?->value !== $mapping->recipientId->value || $now >= $mapping->expiresAt) {
            throw new InvalidArgumentException('Recipient decision is unavailable for this mapping request.');
        }

        return $next;
    }

    private static function withdraw(
        BusinessMappingRecord $mapping,
        BusinessMappingActor $actor,
        DateTimeImmutable $now,
    ): BusinessMappingState {
        if ($mapping->state !== BusinessMappingState::Pending || $actor->isSystem() ||
            $actor->businessId?->value !== $mapping->initiatorId->value || $now >= $mapping->expiresAt) {
            throw new InvalidArgumentException('Only the Initiator may withdraw an unexpired Pending request.');
        }

        return BusinessMappingState::Withdrawn;
    }

    private static function expire(
        BusinessMappingRecord $mapping,
        BusinessMappingActor $actor,
        DateTimeImmutable $now,
    ): BusinessMappingState {
        if ($mapping->state !== BusinessMappingState::Pending || ! $actor->isSystem() || $now < $mapping->expiresAt) {
            throw new InvalidArgumentException('System expiry is available only at or after the fixed deadline.');
        }

        return BusinessMappingState::Expired;
    }

    private static function deactivate(
        BusinessMappingRecord $mapping,
        BusinessMappingActor $actor,
        BusinessMappingEndpoint $distributor,
        BusinessMappingEndpoint $shop,
    ): BusinessMappingState {
        if ($mapping->state !== BusinessMappingState::Active || ! $actor->isSystem() ||
            ($distributor->state === BusinessState::Active && $shop->state === BusinessState::Active)) {
            throw new InvalidArgumentException('Automatic deactivation requires an affected inactive endpoint.');
        }

        return BusinessMappingState::Deactivated;
    }

    private static function reactivate(
        BusinessMappingRecord $mapping,
        BusinessMappingActor $actor,
        BusinessMappingEndpoint $distributor,
        BusinessMappingEndpoint $shop,
    ): BusinessMappingState {
        if ($mapping->state !== BusinessMappingState::Deactivated || ! $actor->isSystem() ||
            $distributor->state !== BusinessState::Active || $shop->state !== BusinessState::Active ||
            ! $distributor->mappingEligible || ! $shop->mappingEligible) {
            throw new InvalidArgumentException('Current endpoint eligibility is required for reactivation.');
        }

        return BusinessMappingState::Active;
    }

    private static function terminate(
        BusinessMappingRecord $mapping,
        BusinessMappingActor $actor,
    ): BusinessMappingState {
        if (! in_array($mapping->state, [BusinessMappingState::Active, BusinessMappingState::Deactivated], true) ||
            $actor->isSystem() || ($actor->businessId?->value !== $mapping->pair->distributorId->value &&
                $actor->businessId?->value !== $mapping->pair->shopId->value)) {
            throw new InvalidArgumentException('Termination requires either authorized related business.');
        }

        return BusinessMappingState::Terminated;
    }

    private static function assertExactEndpoints(
        BusinessMappingRecord $mapping,
        BusinessMappingEndpoint $distributor,
        BusinessMappingEndpoint $shop,
    ): void {
        if ($distributor->kind->value !== 'distributor' || $shop->kind->value !== 'shop' ||
            $distributor->id->value !== $mapping->pair->distributorId->value ||
            $shop->id->value !== $mapping->pair->shopId->value) {
            throw new InvalidArgumentException('Mapping operation requires the exact Distributor–Shop endpoints.');
        }
    }
}
