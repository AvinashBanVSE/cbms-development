<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\CanonicalIngress;
use App\Application\Installation\InstallationOwnerDeliveryReconciliation;
use App\Application\Installation\InstallationOwnerDeliveryReconciliationOutcome;
use App\Application\Installation\InstallationStagingPlan;
use App\Shared\Identity\CanonicalIdentifier;
use PHPUnit\Framework\TestCase;

final class InstallationOwnerDeliveryReconciliationTest extends TestCase
{
    public function test_provider_evidence_matches_only_the_exact_staged_delivery_identity(): void
    {
        $plan = $this->plan();
        $setup = CanonicalIdentifier::generate();
        $purpose = 'installation.temporary';
        $deliveryReference = 'provider-delivery:stable-1';
        $result = new InstallationOwnerDeliveryReconciliation(
            InstallationOwnerDeliveryReconciliationOutcome::NotDelivered,
            'provider-evidence:stable-1',
            $plan->target,
            $plan->generation,
            $plan->inputFingerprint,
            $setup,
            $purpose,
            $deliveryReference,
        );

        self::assertTrue($result->matches($plan, $setup->value, $purpose, $deliveryReference));

        $otherTargetPlan = $this->plan(target: CanonicalIdentifier::generate());
        $otherGenerationPlan = $this->plan(target: $plan->target, generation: $plan->generation + 1);
        $otherFingerprintPlan = $this->plan(target: $plan->target, email: 'different@example.test');
        /** @var list<array{InstallationStagingPlan, string, string, string}> $mismatches */
        $mismatches = [
            [$otherTargetPlan, $setup->value, $purpose, $deliveryReference],
            [$otherGenerationPlan, $setup->value, $purpose, $deliveryReference],
            [$otherFingerprintPlan, $setup->value, $purpose, $deliveryReference],
            [$plan, CanonicalIdentifier::generate()->value, $purpose, $deliveryReference],
            [$plan, $setup->value, 'installation.email', $deliveryReference],
            [$plan, $setup->value, $purpose, 'provider-delivery:other'],
        ];

        foreach ($mismatches as [$candidate, $candidateSetup, $candidatePurpose, $candidateReference]) {
            self::assertFalse($result->matches($candidate, $candidateSetup, $candidatePurpose, $candidateReference));
        }
    }

    private function plan(
        ?CanonicalIdentifier $target = null,
        string $email = 'owner@example.test',
        int $generation = 1,
    ): InstallationStagingPlan {
        $draft = new InstallationStagingPlan(
            $target ?? CanonicalIdentifier::generate(), 'secret-one', $generation, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), $email,
            'both_required', str_repeat('0', 64),
        );

        return new InstallationStagingPlan(
            $draft->target, $draft->secretId, $draft->generation, $draft->operatorReference,
            $draft->ingress, $draft->operatorAuthorization, $draft->legalName, $draft->legalForm,
            $draft->professionalName, $draft->professionalAssociationReference, $draft->owners,
            $draft->accountSubject, $draft->email, $draft->credentialMode, $draft->computedFingerprint(),
        );
    }
}
