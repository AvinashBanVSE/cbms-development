<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\CustomerExportManifestDisclosure;
use App\Application\DataGovernance\CustomerExportManifestDisclosureEvidence;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportManifestVerification;
use App\Domain\DataGovernance\CustomerExportRequestLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CustomerExportManifestDisclosureTest extends TestCase
{
    public function test_fresh_authority_yields_safe_metadata_without_storage_locator(): void
    {
        $manifest = $this->manifest();
        $view = CustomerExportManifestDisclosure::fromVerifiedManifest($manifest, $this->evidence($manifest));

        self::assertSame('organization:customer-1', $view->scopeReference);
        self::assertSame(['business.records' => 1], $view->includedCounts);
        self::assertSame(['field:provider_secret'], $view->intentionallyOmittedReferences);
        self::assertSame('file:export-1', $view->files[0]->fileId);
        self::assertStringNotContainsString('internal-object', json_encode($view, JSON_THROW_ON_ERROR));
    }

    public function test_stale_metadata_authority_or_unverified_manifest_is_not_disclosed(): void
    {
        $manifest = $this->manifest();
        $evidence = $this->evidence($manifest, null);
        $unverified = $this->unverifiedManifest();
        $differentPackage = $this->manifest();
        foreach ([[$manifest, $evidence], [$unverified, $this->evidence($unverified)],
            [$differentPackage, $this->evidence($manifest)]] as [$targetManifest, $facts]) {
            try {
                CustomerExportManifestDisclosure::fromVerifiedManifest($targetManifest, $facts);
                self::fail('Unverified or unauthorized export manifest was disclosed.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export manifest disclosure is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_disclosure_evidence_cannot_be_reused_after_manifest_changes(): void
    {
        $manifest = $this->manifest();
        $evidence = $this->evidence($manifest);
        $changedUnverified = new CustomerExportManifest(
            $manifest->packageId, $manifest->operationId, $manifest->requestSelectionFingerprint,
            $manifest->authorizedContext, $manifest->scopeReference, $manifest->schemaVersion,
            $manifest->selectedTypeIds, ['business.records' => 2], $manifest->intentionallyOmittedReferences,
            $manifest->missingOrFailedReferences, $manifest->sourceCutoff, $manifest->generatedAt,
            $manifest->files, $manifest->provenanceReferences,
        );
        $changed = $changedUnverified->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $changedUnverified->fingerprint(),
            new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        ));

        try {
            CustomerExportManifestDisclosure::fromVerifiedManifest($changed, $evidence);
            self::fail('Disclosure evidence for an earlier manifest was reused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export manifest disclosure is unavailable.', $exception->getMessage());
        }
    }

    private function manifest(): CustomerExportManifest
    {
        $manifest = $this->unverifiedManifest();

        return $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        ));
    }

    private function unverifiedManifest(): CustomerExportManifest
    {
        return new CustomerExportManifest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            CustomerExportRequestLifecycle::selectionFingerprint(
                'organization', 'organization:customer-1', 'json_v1', ['business.records'],
                new DateTimeImmutable('2026-02-01T00:00:00Z'),
            ), 'organization',
            'organization:customer-1', 'json_v1', ['business.records'], ['business.records' => 1],
            ['field:provider_secret'], [], new DateTimeImmutable('2026-02-01T00:00:00Z'),
            new DateTimeImmutable('2026-02-02T00:00:00Z'), [new CustomerExportFile(
                'file:export-1', ObjectStorageReference::fromStrings('exports', 'internal-object'), 3, 2048,
                hash('sha256', 'export-file'), 'source:business-record-collection', true, 'key-reference:secret',
            )], ['source:business-record-collection'],
        );
    }

    private function evidence(CustomerExportManifest $manifest, ?bool $authority = true): CustomerExportManifestDisclosureEvidence
    {
        return new CustomerExportManifestDisclosureEvidence(
            $manifest->packageId, $manifest->authorizedContext, $manifest->scopeReference, $manifest->fingerprint(),
            $authority, true, true, true, true, true,
        );
    }
}
