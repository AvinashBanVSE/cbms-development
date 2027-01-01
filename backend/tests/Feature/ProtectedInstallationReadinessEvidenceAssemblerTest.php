<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\CanonicalIngress;
use App\Application\Installation\InstallationReadinessEvidenceState;
use App\Application\Installation\InstallationStagingPlan;
use App\Application\Installation\InstallationStagingReconciliation;
use App\Application\Installation\ProtectedInstallationReadinessEvidence;
use App\Application\Installation\ProtectedInstallationReadinessEvidenceAssembler;
use App\Application\Installation\ProtectedInstallationReadinessEvidenceComponent;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProtectedInstallationReadinessEvidenceAssemblerTest extends TestCase
{
    public function test_assembler_composes_bound_non_secret_readiness_evidence(): void
    {
        $target = CanonicalIdentifier::generate();
        $owner = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $unboundPlan = new InstallationStagingPlan(
            $target, 'secret-one', 2, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 3),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [$owner], $account, 'owner@example.test', 'both_required', str_repeat('0', 64),
        );
        $plan = new InstallationStagingPlan(
            $target, $unboundPlan->secretId, $unboundPlan->generation, $unboundPlan->operatorReference,
            $unboundPlan->ingress, $unboundPlan->operatorAuthorization, $unboundPlan->legalName,
            $unboundPlan->legalForm, $unboundPlan->professionalName,
            $unboundPlan->professionalAssociationReference, $unboundPlan->owners,
            $unboundPlan->accountSubject, $unboundPlan->email, $unboundPlan->credentialMode,
            $unboundPlan->computedFingerprint(),
        );
        $reconciliation = new InstallationStagingReconciliation(
            $target, $plan->secretId, $plan->generation, $plan->inputFingerprint, CarbonImmutable::now(),
        );
        $databaseValidUntil = CarbonImmutable::now()->addMinutes(10);
        $components = [
            $this->component($plan, 'database.reference', $databaseValidUntil),
            $this->component($plan, 'secret-manager.reference'),
            $this->component($plan, 'owner.reference'),
            $this->component($plan, 'account.reference'),
            $this->component($plan, 'email.reference'),
            $this->component($plan, 'credential.reference'),
            $this->component($plan, 'mfa.reference'),
            $this->component($plan, 'provider.reference', purpose: 'installation.owner'),
            $this->component($plan, 'sender.reference'),
            $this->component($plan, 'configuration.reference'),
            $this->component($plan, 'recovery.reference'),
            $this->component($plan, 'audit.reference'),
        ];

        $evidence = (new ProtectedInstallationReadinessEvidenceAssembler)->assemble(
            $plan, $reconciliation,
            $components[0], $components[1], $components[2], $components[3],
            $components[4], $components[5], $components[6], $components[7],
            $components[8], $components[9], $components[10], $components[11],
            CarbonImmutable::now()->addHour(), 'installation.owner',
        );

        self::assertSame($target->value, $evidence->target->value);
        self::assertSame($plan->generation, $evidence->generation);
        self::assertSame($plan->operatorReference, $evidence->operatorReference);
        self::assertSame($plan->owners, $evidence->ownerIds);
        self::assertSame($plan->accountSubject->value, $evidence->accountSubject->value);
        self::assertSame($plan->email, $evidence->email);
        self::assertSame($plan->credentialMode, $evidence->credentialMode);
        self::assertCount(12, $evidence->states());
        self::assertSame('database.reference', $evidence->databaseReference);
        self::assertSame('secret-manager.reference', $evidence->secretManagerReference);
        self::assertSame('provider.reference', $evidence->providerRouteReference);
        self::assertSame('sender.reference', $evidence->senderReference);
        self::assertSame('configuration.reference', $evidence->configurationReference);
        self::assertSame('installation.owner', $evidence->providerPurpose);
        self::assertSame($databaseValidUntil, $evidence->validUntil);
    }

    public function test_component_rejects_control_characters_in_evidence_references(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProtectedInstallationReadinessEvidenceComponent(
            InstallationReadinessEvidenceState::Verified,
            "database\nreference",
            CanonicalIdentifier::generate(), 'secret-one', 1, str_repeat('a', 64),
            CarbonImmutable::now()->addHour(),
        );
    }

    public function test_readiness_evidence_rejects_control_characters_in_identity_mode_and_source_references(): void
    {
        foreach ([
            ['operatorReference' => "operator\nreference"],
            ['credentialMode' => "both\trequired"],
            ['databaseReference' => "database\nreference"],
            ['secretManagerReference' => "secret\0manager"],
            ['providerRouteReference' => "route\rreference"],
            ['senderReference' => "sender\x7freference"],
            ['configurationReference' => "configuration\nreference"],
        ] as $override) {
            try {
                $this->readinessEvidence($override);
                self::fail('Control characters in readiness evidence were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Protected installation readiness evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_assembler_rejects_a_plan_reconciliation_mismatch_before_composition(): void
    {
        $plan = new InstallationStagingPlan(
            CanonicalIdentifier::generate(), 'secret-one', 1, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            'both_required', str_repeat('a', 64),
        );
        $reconciliation = new InstallationStagingReconciliation(
            CanonicalIdentifier::generate(), 'secret-one', 1, $plan->inputFingerprint,
            CarbonImmutable::now(),
        );

        $this->expectException(InvalidArgumentException::class);
        $component = new ProtectedInstallationReadinessEvidenceComponent(
            InstallationReadinessEvidenceState::Verified, 'evidence.reference',
            $plan->target, $plan->secretId, $plan->generation, $plan->inputFingerprint,
            CarbonImmutable::now()->addHour(), 'installation',
        );
        (new ProtectedInstallationReadinessEvidenceAssembler)->assemble(
            $plan,
            $reconciliation,
            $component, $component, $component, $component, $component, $component,
            $component, $component, $component, $component, $component, $component,
            CarbonImmutable::now()->addMinute(),
            'installation',
        );
    }

    public function test_assembler_rejects_a_malformed_provider_purpose(): void
    {
        $plan = new InstallationStagingPlan(
            CanonicalIdentifier::generate(), 'secret-one', 1, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            'both_required', str_repeat('a', 64),
        );
        $reconciliation = new InstallationStagingReconciliation(
            $plan->target, 'secret-one', 1, $plan->inputFingerprint, CarbonImmutable::now(),
        );
        $component = new ProtectedInstallationReadinessEvidenceComponent(
            InstallationReadinessEvidenceState::Verified, 'evidence.reference',
            $plan->target, $plan->secretId, $plan->generation, $plan->inputFingerprint,
            CarbonImmutable::now()->addHour(),
        );

        $this->expectException(InvalidArgumentException::class);
        (new ProtectedInstallationReadinessEvidenceAssembler)->assemble(
            $plan,
            $reconciliation,
            $component, $component, $component, $component, $component, $component,
            $component, $component, $component, $component, $component, $component,
            CarbonImmutable::now()->addMinute(),
            "provider\npurpose",
        );
    }

    public function test_assembler_rejects_provider_purpose_not_bound_to_route_evidence(): void
    {
        $plan = new InstallationStagingPlan(
            CanonicalIdentifier::generate(), 'secret-one', 1, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            'both_required', str_repeat('a', 64),
        );
        $reconciliation = new InstallationStagingReconciliation(
            $plan->target, $plan->secretId, $plan->generation, $plan->inputFingerprint, CarbonImmutable::now(),
        );
        $component = $this->component($plan, 'evidence.reference');
        $providerRoute = $this->component($plan, 'qualified-route.reference', purpose: 'installation.recovery');

        $this->expectException(InvalidArgumentException::class);
        (new ProtectedInstallationReadinessEvidenceAssembler)->assemble(
            $plan,
            $reconciliation,
            $component, $component, $component, $component, $component, $component,
            $component, $providerRoute, $component, $component, $component, $component,
            CarbonImmutable::now()->addMinute(),
            'installation.owner',
        );
    }

    public function test_assembler_rejects_evidence_bound_to_another_installation_generation(): void
    {
        $target = CanonicalIdentifier::generate();
        $plan = new InstallationStagingPlan(
            $target, 'secret-one', 2, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            'both_required', str_repeat('a', 64),
        );
        $reconciliation = new InstallationStagingReconciliation($target, 'secret-one', 2,
            $plan->inputFingerprint, CarbonImmutable::now());
        $stale = new ProtectedInstallationReadinessEvidenceComponent(
            InstallationReadinessEvidenceState::Verified, 'evidence.reference',
            $target, 'secret-one', 1, $plan->inputFingerprint,
            CarbonImmutable::now()->addHour(),
        );
        $current = $this->component($plan, 'evidence.reference', purpose: 'installation');

        $this->expectException(InvalidArgumentException::class);
        (new ProtectedInstallationReadinessEvidenceAssembler)->assemble(
            $plan, $reconciliation, $stale, $current, $current, $current, $current, $current,
            $current, $current, $current, $current, $current, $current,
            CarbonImmutable::now()->addMinute(), 'installation',
        );
    }

    private function component(
        InstallationStagingPlan $plan,
        string $reference,
        ?CarbonImmutable $validUntil = null,
        ?string $purpose = null,
    ): ProtectedInstallationReadinessEvidenceComponent {
        return new ProtectedInstallationReadinessEvidenceComponent(
            InstallationReadinessEvidenceState::Verified, $reference,
            $plan->target, $plan->secretId, $plan->generation, $plan->inputFingerprint,
            $validUntil ?? CarbonImmutable::now()->addHour(), $purpose,
        );
    }

    /** @param array<string,string> $override */
    private function readinessEvidence(array $override = []): ProtectedInstallationReadinessEvidence
    {
        $state = InstallationReadinessEvidenceState::Verified;

        return new ProtectedInstallationReadinessEvidence(
            CanonicalIdentifier::generate(), 1, $override['operatorReference'] ?? 'operator.reference',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            $override['credentialMode'] ?? 'both_required',
            $state, $state, $state, $state, $state, $state, $state, $state, $state, $state, $state, $state,
            CarbonImmutable::now()->addHour(), $override['databaseReference'] ?? 'database.reference',
            $override['secretManagerReference'] ?? 'secret-manager.reference',
            $override['providerRouteReference'] ?? 'route.reference',
            $override['senderReference'] ?? 'sender.reference',
            $override['configurationReference'] ?? 'configuration.reference', 'installation.owner',
        );
    }
}
