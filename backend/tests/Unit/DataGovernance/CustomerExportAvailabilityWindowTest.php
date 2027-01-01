<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\CustomerExportAvailabilityWindow;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportManifestVerification;
use App\Domain\DataGovernance\CustomerExportRequestLifecycle;
use App\Domain\DataGovernance\OffboardingDownloadWindow;
use App\Domain\DataGovernance\OffboardingDownloadWindowConfiguration;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CustomerExportAvailabilityWindowTest extends TestCase
{
    public function test_routine_window_binds_verified_package_and_closes_after_seven_days(): void
    {
        $manifest = $this->verifiedManifest();
        $availableAt = new DateTimeImmutable('2026-02-04T12:00:00Z');
        $window = CustomerExportAvailabilityWindow::routine($manifest, $availableAt);

        self::assertSame($manifest->packageId->value, $window->packageId);
        self::assertSame($availableAt, $window->availableAt);
        self::assertSame('2026-02-11T12:00:00+00:00', $window->expiresAt->format('Y-m-d\TH:i:sP'));
        self::assertTrue($window->allows($manifest, $availableAt));
        self::assertFalse($window->allows($manifest, $window->expiresAt));
        self::assertFalse($window->allows($this->verifiedManifest(), $availableAt));
    }

    public function test_offboarding_window_uses_the_existing_thirty_day_availability_deadline(): void
    {
        $manifest = $this->verifiedManifest();
        $readyAt = new DateTimeImmutable('2026-02-04T00:00:00Z');
        $offboarding = OffboardingDownloadWindow::open(
            $manifest->packageId,
            $readyAt,
            new DateTimeImmutable('2026-02-05T00:00:00Z'),
            true,
            true,
            true,
        );
        $window = CustomerExportAvailabilityWindow::offboarding($manifest, $offboarding);

        self::assertSame($offboarding->closesAt, $window->expiresAt);
        self::assertTrue($window->allows($manifest, $offboarding->availableAt));
        self::assertFalse($window->allows($manifest, $offboarding->closesAt));
    }

    public function test_configured_offboarding_deadline_and_configuration_identity_reach_export_availability(): void
    {
        $manifest = $this->verifiedManifest();
        $readyAt = new DateTimeImmutable('2026-02-04T00:00:00Z');
        $configurationId = CanonicalIdentifier::generate();
        $offboarding = OffboardingDownloadWindow::open(
            $manifest->packageId,
            $readyAt,
            new DateTimeImmutable('2026-02-05T00:00:00Z'),
            true,
            true,
            true,
            new OffboardingDownloadWindowConfiguration(
                45,
                $configurationId,
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
                true,
            ),
        );
        $window = CustomerExportAvailabilityWindow::offboarding($manifest, $offboarding);

        self::assertSame($offboarding->closesAt, $window->expiresAt);
        self::assertSame($configurationId->value, $window->offboardingConfigurationId?->value);
        self::assertTrue($window->allows($manifest, $offboarding->availableAt));
        self::assertFalse($window->allows($manifest, $offboarding->closesAt));
    }

    public function test_unverified_package_cannot_open_a_routine_window(): void
    {
        $manifest = $this->unverifiedManifest();

        try {
            CustomerExportAvailabilityWindow::routine($manifest, new DateTimeImmutable('2026-02-04T00:00:00Z'));
            self::fail('An unverified package opened a download window.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export availability is not eligible.', $exception->getMessage());
        }
    }

    public function test_verified_but_incomplete_package_cannot_open_routine_or_offboarding_availability(): void
    {
        $manifest = $this->incompleteVerifiedManifest();
        self::assertTrue($manifest->isVerified());
        self::assertFalse($manifest->isCompleteForAuthorizedScope());

        try {
            CustomerExportAvailabilityWindow::routine($manifest, new DateTimeImmutable('2026-02-05T00:00:00Z'));
            self::fail('An incomplete verified export opened routine availability.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export availability is not eligible.', $exception->getMessage());
        }

        $readyAt = new DateTimeImmutable('2026-02-04T00:00:00Z');
        $offboarding = OffboardingDownloadWindow::open(
            $manifest->packageId,
            $readyAt,
            $readyAt->modify('+1 day'),
            true,
            true,
            true,
        );
        try {
            CustomerExportAvailabilityWindow::offboarding($manifest, $offboarding);
            self::fail('An incomplete verified export opened offboarding availability.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export availability is not eligible.', $exception->getMessage());
        }
    }

    public function test_window_cannot_be_reused_for_changed_manifest_contents_with_the_same_package_id(): void
    {
        $manifest = $this->verifiedManifest();
        $window = CustomerExportAvailabilityWindow::routine(
            $manifest,
            new DateTimeImmutable('2026-02-04T00:00:00Z'),
        );
        $changedManifest = new CustomerExportManifest(
            $manifest->packageId,
            CanonicalIdentifier::generate(),
            $manifest->requestSelectionFingerprint,
            $manifest->authorizedContext,
            $manifest->scopeReference,
            $manifest->schemaVersion,
            $manifest->selectedTypeIds,
            ['business.records' => 1],
            $manifest->intentionallyOmittedReferences,
            $manifest->missingOrFailedReferences,
            $manifest->sourceCutoff,
            $manifest->generatedAt,
            $manifest->files,
            $manifest->provenanceReferences,
        );
        $verifiedChangedManifest = $changedManifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(),
            $changedManifest->fingerprint(),
            new DateTimeImmutable('2026-02-03T00:00:00Z'),
            true,
        ));

        self::assertFalse($window->allows($verifiedChangedManifest, $window->availableAt));
    }

    private function verifiedManifest(): CustomerExportManifest
    {
        $manifest = $this->unverifiedManifest();

        return $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(),
            $manifest->fingerprint(),
            new DateTimeImmutable('2026-02-03T00:00:00Z'),
            true,
        ));
    }

    private function incompleteVerifiedManifest(): CustomerExportManifest
    {
        $source = $this->unverifiedManifest();
        $manifest = new CustomerExportManifest(
            $source->packageId,
            $source->operationId,
            $source->requestSelectionFingerprint,
            $source->authorizedContext,
            $source->scopeReference,
            $source->schemaVersion,
            $source->selectedTypeIds,
            $source->includedCounts,
            $source->intentionallyOmittedReferences,
            ['extractor:required-records-failed'],
            $source->sourceCutoff,
            $source->generatedAt,
            $source->files,
            $source->provenanceReferences,
        );

        return $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(),
            $manifest->fingerprint(),
            new DateTimeImmutable('2026-02-03T00:00:00Z'),
            true,
        ));
    }

    private function unverifiedManifest(): CustomerExportManifest
    {
        $operationId = CanonicalIdentifier::generate();
        $cutoff = new DateTimeImmutable('2026-02-01T00:00:00Z');

        return new CustomerExportManifest(
            CanonicalIdentifier::generate(),
            $operationId,
            CustomerExportRequestLifecycle::selectionFingerprint(
                'organization', 'organization:customer-1', 'json_v1', ['business.records'], $cutoff,
            ),
            'organization',
            'organization:customer-1',
            'json_v1',
            ['business.records'],
            ['business.records' => 0],
            [],
            [],
            $cutoff,
            new DateTimeImmutable('2026-02-02T00:00:00Z'),
            [],
            [],
        );
    }
}
