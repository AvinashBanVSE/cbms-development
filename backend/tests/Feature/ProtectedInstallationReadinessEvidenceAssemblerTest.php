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
    public function test_readiness_evidence_requires_a_list_of_canonical_owner_ids(): void
    {
        foreach ([
            ['not-a-canonical-owner'],
            ['owner' => CanonicalIdentifier::generate()],
            [],
        ] as $ownerIds) {
            try {
                $this->readinessEvidence(['ownerIds' => $ownerIds]);
                self::fail('Malformed readiness owner evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Protected installation readiness evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_assembler_composes_bound_non_secret_readiness_evidence(): void
    {
        [$plan, $reconciliation] = $this->stagedPlan(2, 3);
        $target = $plan->target;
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
            $this->component($plan, 'sender.reference', purpose: 'installation.owner'),
            $this->component($plan, 'configuration.reference', purpose: 'installation.owner'),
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
        self::assertSame($plan->secretId, $evidence->secretId);
        self::assertSame($plan->inputFingerprint, $evidence->inputFingerprint);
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

    public function test_component_rejects_malformed_utf8_in_evidence_references_and_secret_identity(): void
    {
        foreach ([
            ['reference' => "database\xC3\x28reference"],
            ['secretId' => "secret\xC3\x28id"],
        ] as $override) {
            try {
                new ProtectedInstallationReadinessEvidenceComponent(
                    InstallationReadinessEvidenceState::Verified,
                    $override['reference'] ?? 'database.reference',
                    CanonicalIdentifier::generate(),
                    $override['secretId'] ?? 'secret-one',
                    1,
                    str_repeat('a', 64),
                    CarbonImmutable::now()->addHour(),
                );
                self::fail('Malformed UTF-8 in installation readiness identity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Protected installation readiness component is unavailable.', $exception->getMessage());
            }
        }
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
            ['providerRouteReference' => "route\xC3\x28reference"],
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
        [$plan] = $this->stagedPlan();
        $reconciliation = new InstallationStagingReconciliation(
            CanonicalIdentifier::generate(), $plan->secretId, $plan->generation, $plan->inputFingerprint,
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
        [$plan, $reconciliation] = $this->stagedPlan();
        $component = $this->component($plan, 'evidence.reference', purpose: 'installation.owner');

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
        [$plan, $reconciliation] = $this->stagedPlan();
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

    public function test_assembler_rejects_sender_or_configuration_evidence_for_another_purpose(): void
    {
        [$plan, $reconciliation] = $this->stagedPlan();
        $component = $this->component($plan, 'evidence.reference', purpose: 'installation.owner');
        foreach (['sender', 'configuration'] as $mismatchedDimension) {
            $mismatched = $this->component($plan, 'mismatched.reference', purpose: 'installation.recovery');
            $sender = $mismatchedDimension === 'sender' ? $mismatched : $component;
            $configuration = $mismatchedDimension === 'configuration' ? $mismatched : $component;

            try {
                (new ProtectedInstallationReadinessEvidenceAssembler)->assemble(
                    $plan, $reconciliation, $component, $component, $component, $component,
                    $component, $component, $component, $component, $sender, $configuration,
                    $component, $component, CarbonImmutable::now()->addMinute(), 'installation.owner',
                );
                self::fail('Purpose mismatched communication evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Protected installation readiness evidence binding is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_assembler_rejects_sender_or_configuration_evidence_without_purpose(): void
    {
        [$plan, $reconciliation] = $this->stagedPlan();
        $component = $this->component($plan, 'evidence.reference', purpose: 'installation.owner');
        $unbound = $this->component($plan, 'unbound.reference');
        foreach ([[$unbound, $component], [$component, $unbound]] as [$sender, $configuration]) {
            try {
                (new ProtectedInstallationReadinessEvidenceAssembler)->assemble(
                    $plan, $reconciliation, $component, $component, $component, $component,
                    $component, $component, $component, $component, $sender, $configuration,
                    $component, $component, CarbonImmutable::now()->addMinute(), 'installation.owner',
                );
                self::fail('Purpose-unbound communication evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Protected installation readiness evidence binding is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_assembler_rejects_evidence_bound_to_another_installation_generation(): void
    {
        $target = CanonicalIdentifier::generate();
        [$plan, $reconciliation] = $this->stagedPlan(2, 1, $target);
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

    /** @return array{InstallationStagingPlan, InstallationStagingReconciliation} */
    private function stagedPlan(
        int $generation = 1,
        int $ingressGeneration = 1,
        ?CanonicalIdentifier $target = null,
    ): array {
        $draft = new InstallationStagingPlan(
            $target ?? CanonicalIdentifier::generate(), 'secret-one', $generation, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', $ingressGeneration),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            'both_required', str_repeat('0', 64),
        );
        $plan = new InstallationStagingPlan(
            $draft->target, $draft->secretId, $draft->generation, $draft->operatorReference,
            $draft->ingress, $draft->operatorAuthorization, $draft->legalName, $draft->legalForm,
            $draft->professionalName, $draft->professionalAssociationReference, $draft->owners,
            $draft->accountSubject, $draft->email, $draft->credentialMode, $draft->computedFingerprint(),
        );

        return [$plan, new InstallationStagingReconciliation(
            $plan->target, $plan->secretId, $plan->generation, $plan->inputFingerprint, CarbonImmutable::now(),
        )];
    }

    /** @param array<string,mixed> $override */
    private function readinessEvidence(array $override = []): ProtectedInstallationReadinessEvidence
    {
        $state = InstallationReadinessEvidenceState::Verified;

        return new ProtectedInstallationReadinessEvidence(
            CanonicalIdentifier::generate(), 1, $override['operatorReference'] ?? 'operator.reference',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            $override['ownerIds'] ?? [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            $override['credentialMode'] ?? 'both_required',
            $state, $state, $state, $state, $state, $state, $state, $state, $state, $state, $state, $state,
            CarbonImmutable::now()->addHour(), $override['databaseReference'] ?? 'database.reference',
            $override['secretManagerReference'] ?? 'secret-manager.reference',
            $override['providerRouteReference'] ?? 'route.reference',
            $override['senderReference'] ?? 'sender.reference',
            $override['configurationReference'] ?? 'configuration.reference', 'installation.owner',
            'secret-reference', str_repeat('a', 64),
        );
    }
}
