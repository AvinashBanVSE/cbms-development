<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\CapacityReservation;
use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationCapacity;
use App\Application\Provisioning\CreationPlan;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** AR-01/04 participant for the pre-account step of AtomicCreationContract. */
final readonly class CommercialInitialProvisioning
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CapacityReservation $reservations,
    ) {}

    /**
     * Only the owning commercial configuration reader supplies eligible offers.
     * A selected regular arrangement takes precedence. Never substitute a Trial
     * after a selected arrangement fails validation or authorization.
     *
     * @param  array<array-key,CommercialInitialOffer>  $eligibleTrials
     */
    public function establish(TrustedContext $actor, CreationPlan $plan, string $attempt,
        ?CommercialInitialOffer $regular, array $eligibleTrials, string $reason): CreationCapacity
    {
        if (DB::transactionLevel() < 1 || $plan->kind->isUnit() || $plan->accountBinding === null
            || $plan->profile === null || $actor->purpose !== 'provisioning'
            || $actor->actor->value !== $actor->account->value || ! $plan->permitsCreator($actor->kind, $actor->context)) {
            throw new InvalidArgumentException('Initial commercial creation context is unavailable.');
        }
        if ($regular === null && (! array_is_list($eligibleTrials) || count($eligibleTrials) !== 1)) {
            throw new InvalidArgumentException('Initial Trial selection is missing or ambiguous.');
        }
        $offer = $regular ?? $eligibleTrials[0];
        $target = $regular === null ? CommercialSubscriptionState::Trial : CommercialSubscriptionState::Active;
        $family = $plan->kind === BusinessKind::Provider
            ? CommercialSubscriptionFamily::ServiceProvider : CommercialSubscriptionFamily::Customer;
        $provider = $actor->kind === 'provider' ? $actor->context : $plan->selectedProvider;
        $definition = $offer->subscription;
        if ($offer->activation !== $target || $definition->family !== $family
            || $definition->subjectReference !== $plan->business->value
            || $offer->provider?->value !== $provider?->value
            || ($offer->capacity->providerCustomer !== null) !== ($provider !== null)) {
            throw new InvalidArgumentException('Initial commercial offering does not match the creation plan.');
        }

        return DB::transaction(function () use ($actor, $plan, $attempt, $offer, $definition, $target, $provider, $reason): CreationCapacity {
            SecurityChangeFence::acquire();
            if (DB::table('execution_attempts')->where('id', $attempt)->where('owner', 'business-identity')
                ->where('operation', $plan->operation())->where('context_key', $actor->context->value)
                ->where('request_binding', $plan->binding($actor))->where('status', 'pending')->lockForUpdate()->first() === null
                || DB::table('business_entities')->where('id', $plan->business->value)->where('kind', $plan->kind->value)
                    ->where('state', 'Draft')->where('version', 1)->lockForUpdate()->first() === null) {
                throw new InvalidArgumentException('Initial commercial operation is unavailable.');
            }
            if ($plan->kind === BusinessKind::Organization && DB::table('service_provider_relationships')
                ->where('organization_id', $plan->business->value)->where('provider_kind', $provider === null ? 'main' : 'sub')
                ->where('sub_portal_id', $provider?->value)->where('version', 1)
                ->whereRaw('effective_at <= clock_timestamp()')->sharedLock()->first() === null) {
                throw new InvalidArgumentException('Initial commercial provider relationship is unavailable.');
            }
            $now = CarbonImmutable::now();
            if ($definition->effectiveFrom > $now || ($definition->effectiveUntil !== null && $definition->effectiveUntil <= $now)
                || DB::table('commercial_subscriptions')->where('family', $definition->family->value)
                    ->where('subject_reference', $definition->subjectReference)->exists()
                || ! DB::table('commercial_accounts')->where('stable_reference', $definition->commercialAccountReference)
                    ->where('provider_context_reference', $offer->commercialContext)->exists()) {
                throw new InvalidArgumentException('Initial subscription is unavailable.');
            }
            $this->authority->verify('commercial_subscriptions.initial_activation', $actor->account, [], [
                'attempt' => $attempt, 'subject' => $definition->subjectReference,
                'account' => $definition->commercialAccountReference, 'provider' => $provider?->value,
                'context' => $offer->commercialContext, 'family' => $definition->family->value,
                'product' => $definition->productReference, 'version' => $definition->productVersion,
                'terms' => $definition->termsFingerprint(), 'activation' => $target->value,
                'from' => CommercialInstant::encode($definition->effectiveFrom),
                'until' => $definition->effectiveUntil === null ? null : CommercialInstant::encode($definition->effectiveUntil),
                'acceptance' => $offer->acceptanceReference, 'evidence' => $offer->activationEvidence,
                'user_pool' => $offer->capacity->user, 'provider_pool' => $offer->capacity->providerCustomer,
                'seconds' => $offer->reservationSeconds,
            ], $reason);
            $subscriptions = new CommercialSubscriptionStore($this->authority);
            $id = $subscriptions->createPending($definition, $actor->account, $reason);
            $subscriptions->transition($id, 1, $target, $actor->account, $reason);
            $required = [['pool' => $offer->capacity->user, 'subject' => $plan->accountBinding]];
            if ($offer->capacity->providerCustomer !== null) {
                $required[] = ['pool' => $offer->capacity->providerCustomer, 'subject' => $plan->business->value];
            }
            $offer->capacity->assertReserved($actor, $plan, $required);
            foreach ($required as $reservation) {
                if ($reservation['pool'] === null) {
                    throw new InvalidArgumentException('Missing initial capacity.');
                }
                $this->reservations->reserve($reservation['pool'], $reservation['subject'], $attempt, $offer->reservationSeconds);
            }

            return $offer->capacity;
        });
    }
}
