<?php

declare(strict_types=1);

namespace App\Application\BusinessIdentity;

use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationPlan;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Persists the exact immutable business-identity foundation inside its owning creation attempt. */
final class BusinessIdentityCreationWriter
{
    public function create(
        TrustedContext $actor,
        CreationPlan $plan,
        BusinessIdentityDetails $details,
        string $attempt,
    ): CanonicalIdentifier {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Business Identity creation requires the owning protected transaction.');
        }
        SecurityChangeFence::assertHeld();
        $details->assertEligibleFor($plan->kind);
        if ($actor->purpose !== 'provisioning' || $actor->actor->value !== $actor->account->value ||
            ! $plan->permitsCreator($actor->kind, $actor->context) ||
            ! DB::table('execution_attempts')->where('id', $attempt)->where('owner', 'business-identity')
                ->where('operation', $plan->operation())->where('context_key', $actor->context->value)
                ->where('request_binding', $plan->binding($actor))->where('status', 'pending')->sharedLock()->exists() ||
            DB::table('business_entities')->where('id', $plan->business->value)->exists()) {
            throw new InvalidArgumentException('Exact pending business-identity creation is unavailable.');
        }

        if ($plan->parent !== null && ! DB::table('business_entities')->where('id', $plan->parent->value)
            ->where('kind', BusinessKind::Organization->value)->where('state', 'Active')->sharedLock()->exists()) {
            throw new InvalidArgumentException('Exact active Organization Parent is unavailable.');
        }

        $legalIdentity = $details->legalName === null ? null : CanonicalIdentifier::generate();
        $professionalIdentity = CanonicalIdentifier::generate();
        if ($legalIdentity !== null) {
            DB::table('business_legal_identities')->insert([
                'id' => $legalIdentity->value,
                'legal_name' => $details->legalName,
                'legal_form' => $details->legalForm,
                'created_at' => DB::raw('clock_timestamp()'),
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
        }
        DB::table('business_professional_identities')->insert([
            'id' => $professionalIdentity->value,
            'trading_name' => $details->tradingName,
            'legal_identity_id' => $legalIdentity?->value,
            'created_at' => DB::raw('clock_timestamp()'),
            'updated_at' => DB::raw('clock_timestamp()'),
        ]);
        DB::table('business_entities')->insert([
            'id' => $plan->business->value,
            'kind' => $plan->kind->value,
            'parent_organization_id' => $plan->parent?->value,
            'professional_identity_id' => $professionalIdentity->value,
            'state' => 'Draft',
            'version' => 1,
            'created_at' => DB::raw('clock_timestamp()'),
            'updated_at' => DB::raw('clock_timestamp()'),
        ]);

        if ($plan->kind === BusinessKind::Organization) {
            $this->createOrganizationContext($actor, $plan);
        }

        return $plan->business;
    }

    private function createOrganizationContext(TrustedContext $actor, CreationPlan $plan): void
    {
        $provider = $actor->kind === 'provider' ? $actor->context : $plan->selectedProvider;
        if ($provider !== null && ! DB::table('business_entities')->where('id', $provider->value)
            ->where('kind', BusinessKind::Provider->value)->where('state', 'Active')->sharedLock()->exists()) {
            throw new InvalidArgumentException('Exact active Service Provider is unavailable.');
        }

        DB::table('tenant_contexts')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'organization_id' => $plan->business->value,
            'created_at' => DB::raw('clock_timestamp()'),
        ]);
        DB::table('service_provider_relationships')->insert([
            'organization_id' => $plan->business->value,
            'provider_kind' => $provider === null ? 'main' : 'sub',
            'sub_portal_id' => $provider?->value,
            'version' => 1,
            'effective_at' => DB::raw('clock_timestamp()'),
        ]);
    }
}
