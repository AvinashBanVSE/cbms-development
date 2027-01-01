<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\CustomerExportManifestWorkBinding;
use App\Application\DataGovernance\CustomerExportWorkRegistration;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportManifestVerification;
use App\Domain\DataGovernance\CustomerExportRequestLifecycle;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CustomerExportManifestWorkBindingTest extends TestCase
{
    public function test_complete_verified_manifest_binds_to_exact_registered_export_work(): void
    {
        [$request, $work] = $this->registeredWork();

        CustomerExportManifestWorkBinding::assertCompletes($work, $request, $this->manifest($request));
        self::assertContains('selection:'.$request->selectionFingerprint, $work->versionReferences);
        self::assertContains('request_authority:'.$request->authorityEvidenceReference, $work->versionReferences);
        self::assertContains('request_audit:'.$request->auditEvidenceReference, $work->versionReferences);
    }

    public function test_unverified_incomplete_or_mismatched_export_cannot_complete_work(): void
    {
        [$request, $work] = $this->registeredWork();
        $incomplete = $this->manifest($request, ['record:missing-1']);
        $unverified = $this->manifest($request, [], false);
        $otherRequest = new CustomerExportRequestPlan(
            $request->operationId, $request->authorizedContext, $request->scopeReference,
            $request->schemaVersion, ['business.other'], $request->sourceCutoff,
            CustomerExportRequestLifecycle::selectionFingerprint(
                $request->authorizedContext, $request->scopeReference, $request->schemaVersion,
                ['business.other'], $request->sourceCutoff,
            ),
            $request->authorityEvidenceReference,
            $request->auditEvidenceReference,
        );

        foreach ([$incomplete, $unverified, $this->manifest($otherRequest)] as $manifest) {
            try {
                CustomerExportManifestWorkBinding::assertCompletes($work, $request, $manifest);
                self::fail('Unverified, incomplete, or unrelated export manifest was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export manifest cannot complete unrelated or incomplete work.', $exception->getMessage());
            }
        }
    }

    public function test_manifest_cannot_complete_work_with_a_changed_registered_selection_fingerprint(): void
    {
        [$request, $work] = $this->registeredWork();
        $tamperedWork = new ControlledGovernanceWork(
            $work->workId, $work->logicalOperationId, $work->kind, $work->sourceScope, $work->targetScope,
            hash('sha256', 'different customer export selection'), $work->authorityEvidenceReference,
            $work->versionReferences, $work->sourceCutoff, $work->dueAt, $work->expiresAt,
        );

        try {
            CustomerExportManifestWorkBinding::assertCompletes($tamperedWork, $request, $this->manifest($request));
            self::fail('Manifest for work with a changed selection fingerprint was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export manifest cannot complete unrelated or incomplete work.', $exception->getMessage());
        }
    }

    public function test_manifest_cannot_complete_work_without_the_request_audit_reference(): void
    {
        [$request, $work] = $this->registeredWork();
        $referencesWithoutAudit = array_values(array_filter(
            $work->versionReferences,
            static fn (string $reference): bool => $reference !== 'request_audit:'.$request->auditEvidenceReference,
        ));
        $workWithoutAudit = new ControlledGovernanceWork(
            $work->workId, $work->logicalOperationId, $work->kind, $work->sourceScope, $work->targetScope,
            $work->selectionFingerprint, $work->authorityEvidenceReference, $referencesWithoutAudit,
            $work->sourceCutoff, $work->dueAt, $work->expiresAt,
        );

        try {
            CustomerExportManifestWorkBinding::assertCompletes($workWithoutAudit, $request, $this->manifest($request));
            self::fail('Export manifest completed work without its request audit reference.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export manifest cannot complete unrelated or incomplete work.', $exception->getMessage());
        }
    }

    public function test_manifest_cannot_complete_work_without_the_request_authority_reference(): void
    {
        [$request, $work] = $this->registeredWork();
        $referencesWithoutAuthority = array_values(array_filter(
            $work->versionReferences,
            static fn (string $reference): bool => $reference !== 'request_authority:'.$request->authorityEvidenceReference,
        ));
        $workWithoutAuthority = new ControlledGovernanceWork(
            $work->workId, $work->logicalOperationId, $work->kind, $work->sourceScope, $work->targetScope,
            $work->selectionFingerprint, $work->authorityEvidenceReference, $referencesWithoutAuthority,
            $work->sourceCutoff, $work->dueAt, $work->expiresAt,
        );

        try {
            CustomerExportManifestWorkBinding::assertCompletes($workWithoutAuthority, $request, $this->manifest($request));
            self::fail('Export manifest completed work without its request authority reference.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Customer export manifest cannot complete unrelated or incomplete work.',
                $exception->getMessage(),
            );
        }
    }

    public function test_manifest_cannot_complete_work_with_another_request_authority_reference(): void
    {
        [$request, $work] = $this->registeredWork();
        $workWithOtherAuthority = new ControlledGovernanceWork(
            $work->workId, $work->logicalOperationId, $work->kind, $work->sourceScope, $work->targetScope,
            $work->selectionFingerprint, 'export_authority:another-request',
            $work->versionReferences, $work->sourceCutoff, $work->dueAt, $work->expiresAt,
        );

        try {
            CustomerExportManifestWorkBinding::assertCompletes(
                $workWithOtherAuthority,
                $request,
                $this->manifest($request),
            );
            self::fail('Manifest completed work with authority evidence from another request.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Customer export manifest cannot complete unrelated or incomplete work.',
                $exception->getMessage(),
            );
        }
    }

    /** @return array{CustomerExportRequestPlan, ControlledGovernanceWork} */
    private function registeredWork(): array
    {
        $cutoff = new DateTimeImmutable('2026-02-01T00:00:00Z');
        $types = ['business.records'];
        $request = new CustomerExportRequestPlan(
            CanonicalIdentifier::generate(), 'organization', 'organization:customer-1', 'json_v1', $types,
            $cutoff,
            CustomerExportRequestLifecycle::selectionFingerprint(
                'organization', 'organization:customer-1', 'json_v1', $types, $cutoff,
            ),
            'export_authority:proof-1',
            'audit:export-request-1',
        );
        $work = CustomerExportWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $request,
            new GovernanceWorkScope('organization', 'customer-1'),
            'export_authority:proof-1',
        );

        return [$request, $work];
    }

    /** @param list<string> $missingReferences */
    private function manifest(
        CustomerExportRequestPlan $request,
        array $missingReferences = [],
        bool $verified = true,
    ): CustomerExportManifest {
        $manifest = new CustomerExportManifest(
            CanonicalIdentifier::generate(),
            $request->operationId,
            $request->selectionFingerprint,
            $request->authorizedContext,
            $request->scopeReference,
            $request->schemaVersion,
            $request->selectedTypeIds,
            [$request->selectedTypeIds[0] => 1],
            [],
            $missingReferences,
            $request->sourceCutoff,
            new DateTimeImmutable('2026-02-02T00:00:00Z'),
            [new CustomerExportFile(
                'file:export-1', ObjectStorageReference::fromStrings('exports', 'internal-object'),
                3, 2048, hash('sha256', 'export-file'), 'source:business-record-collection', true,
                'key-reference:secret',
            )],
            ['source:business-record-collection'],
        );

        return $verified ? $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        )) : $manifest;
    }
}
