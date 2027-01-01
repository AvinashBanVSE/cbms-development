<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\CustomerExportWorkRegistration;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\CustomerExportRequestEvidence;
use App\Domain\DataGovernance\CustomerExportRequestLifecycle;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CustomerExportRequestLifecycleTest extends TestCase
{
    public function test_exact_eligible_selection_is_registered_as_pending_scoped_export_work(): void
    {
        $operation = CanonicalIdentifier::generate();
        $scope = new GovernanceWorkScope('organization', 'customer-1');
        $sourceCutoff = new DateTimeImmutable('2026-02-01T00:00:00Z');
        $plan = $this->plan($operation, $scope, $sourceCutoff);
        $work = CustomerExportWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, $scope, 'export_authority:proof-1',
        );

        self::assertSame(['account.identity', 'business.records'], $plan->selectedTypeIds);
        self::assertSame(GovernanceWorkKind::ScopedExport, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame($operation, $work->logicalOperationId);
        self::assertSame($scope, $work->sourceScope);
        self::assertSame($sourceCutoff, $work->sourceCutoff);
        self::assertSame($plan->selectionFingerprint, $work->selectionFingerprint);
        self::assertContains('request_audit:'.$plan->auditEvidenceReference, $work->versionReferences);
    }

    public function test_any_unresolved_or_misbinding_request_gate_denies_planning(): void
    {
        $operation = CanonicalIdentifier::generate();
        $scope = new GovernanceWorkScope('organization', 'customer-1');
        $types = ['business.records', 'account.identity'];
        $cutoff = new DateTimeImmutable('2026-02-01T00:00:00Z');
        $fingerprint = CustomerExportRequestLifecycle::selectionFingerprint(
            'organization', $scope->key(), 'json_v1', ['account.identity', 'business.records'], $cutoff,
        );
        $fields = [
            'requestAuthorityCurrent', 'scopeAndRecipientAuthorized', 'classificationAndDisclosureReviewed',
            'selectedTypesRegistered', 'dependencyInventoryComplete', 'retentionAndLegalRestrictionsChecked',
            'consistentCutoffAvailable', 'sizeAndProcessingReviewComplete', 'auditAvailable',
        ];
        foreach ($fields as $failed) {
            $values = array_fill_keys($fields, true);
            $values[$failed] = null;
            try {
                CustomerExportRequestLifecycle::plan(
                    $operation, 'organization', $scope->key(), 'json_v1', $types, $cutoff,
                    $this->evidence($operation, $scope, $cutoff, $values),
                );
                self::fail("Unresolved export request gate {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export request is not eligible.', $exception->getMessage());
            }
        }

        foreach ([null, 'unsafe audit reference'] as $auditReference) {
            try {
                CustomerExportRequestLifecycle::plan(
                    $operation, 'organization', $scope->key(), 'json_v1', $types, $cutoff,
                    $this->evidence($operation, $scope, $cutoff, auditEvidenceReference: $auditReference),
                );
                self::fail('Export request without safe mandatory audit evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export request is not eligible.', $exception->getMessage());
            }
        }

        foreach ([null, 'https://storage.example/request?token=secret'] as $authorityReference) {
            try {
                CustomerExportRequestLifecycle::plan(
                    $operation, 'organization', $scope->key(), 'json_v1', $types, $cutoff,
                    $this->evidence($operation, $scope, $cutoff, authorityEvidenceReference: $authorityReference),
                );
                self::fail('Export request without a safe authority evidence reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export request is not eligible.', $exception->getMessage());
            }
        }

        $wrongOperation = CanonicalIdentifier::generate();
        try {
            CustomerExportRequestLifecycle::plan(
                $operation, 'organization', $scope->key(), 'json_v1', $types, $cutoff,
                new CustomerExportRequestEvidence(
                    $wrongOperation, 'organization', $scope->key(), 'json_v1', $fingerprint,
                    true, true, true, true, true, true, true, true, true,
                    'export_authority:proof-1',
                    'audit:export-request-1',
                ),
            );
            self::fail('Export evidence bound to another operation was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export request is not eligible.', $exception->getMessage());
        }

        $wrongSelectionFingerprint = CustomerExportRequestLifecycle::selectionFingerprint(
            'organization', $scope->key(), 'json_v1', ['business.records'], $cutoff,
        );
        try {
            CustomerExportRequestLifecycle::plan(
                $operation, 'organization', $scope->key(), 'json_v1', $types, $cutoff,
                new CustomerExportRequestEvidence(
                    $operation, 'organization', $scope->key(), 'json_v1', $wrongSelectionFingerprint,
                    true, true, true, true, true, true, true, true, true,
                    'export_authority:proof-1',
                    'audit:export-request-1',
                ),
            );
            self::fail('Export evidence bound to another selection was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export request is not eligible.', $exception->getMessage());
        }
    }

    public function test_duplicate_or_malformed_type_selection_and_mismatched_work_scope_are_rejected(): void
    {
        $operation = CanonicalIdentifier::generate();
        $scope = new GovernanceWorkScope('organization', 'customer-1');
        $cutoff = new DateTimeImmutable('2026-02-01T00:00:00Z');
        foreach ([['business.records', 'business.records'], ['bad type']] as $types) {
            try {
                CustomerExportRequestLifecycle::plan(
                    $operation, 'organization', $scope->key(), 'json_v1', $types, $cutoff,
                    $this->evidence($operation, $scope, $cutoff),
                );
                self::fail('Invalid export type selection was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export request is not eligible.', $exception->getMessage());
            }
        }

        $plan = $this->plan($operation, $scope, $cutoff);
        try {
            CustomerExportWorkRegistration::preparePending(
                CanonicalIdentifier::generate(), $plan,
                new GovernanceWorkScope('organization', 'different-customer'), 'export_authority:proof-1',
            );
            self::fail('Export work with mismatched scope was registered.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export work registration is unavailable.', $exception->getMessage());
        }

        try {
            CustomerExportWorkRegistration::preparePending(
                CanonicalIdentifier::generate(), $plan, $scope, 'export_authority:another-request',
            );
            self::fail('Export work was registered with authority evidence from another request.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export work registration is unavailable.', $exception->getMessage());
        }
    }

    private function plan(
        CanonicalIdentifier $operation,
        GovernanceWorkScope $scope,
        DateTimeImmutable $cutoff,
    ): CustomerExportRequestPlan {
        return CustomerExportRequestLifecycle::plan(
            $operation, 'organization', $scope->key(), 'json_v1', ['business.records', 'account.identity'], $cutoff,
            $this->evidence($operation, $scope, $cutoff),
        );
    }

    /** @param array<string, bool|null>|null $values */
    private function evidence(
        CanonicalIdentifier $operation,
        GovernanceWorkScope $scope,
        DateTimeImmutable $cutoff,
        ?array $values = null,
        ?string $authorityEvidenceReference = 'export_authority:proof-1',
        ?string $auditEvidenceReference = 'audit:export-request-1',
    ): CustomerExportRequestEvidence {
        $fingerprint = CustomerExportRequestLifecycle::selectionFingerprint(
            'organization', $scope->key(), 'json_v1', ['account.identity', 'business.records'], $cutoff,
        );
        $gate = static fn (string $name): ?bool => $values !== null && array_key_exists($name, $values) ? $values[$name] : true;

        return new CustomerExportRequestEvidence(
            $operation, 'organization', $scope->key(), 'json_v1', $fingerprint,
            $gate('requestAuthorityCurrent'), $gate('scopeAndRecipientAuthorized'),
            $gate('classificationAndDisclosureReviewed'), $gate('selectedTypesRegistered'),
            $gate('dependencyInventoryComplete'), $gate('retentionAndLegalRestrictionsChecked'),
            $gate('consistentCutoffAvailable'), $gate('sizeAndProcessingReviewComplete'), $gate('auditAvailable'),
            $authorityEvidenceReference,
            $auditEvidenceReference,
        );
    }
}
