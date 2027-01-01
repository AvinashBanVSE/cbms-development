<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\OffboardingDownloadWindow;
use App\Domain\DataGovernance\OffboardingDownloadWindowConfiguration;
use App\Domain\DataGovernance\OffboardingWindowCompletionEvidence;
use App\Domain\DataGovernance\OffboardingWindowOutcome;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OffboardingDownloadWindowTest extends TestCase
{
    public function test_window_starts_at_actual_authorized_availability_and_uses_thirty_calendar_days(): void
    {
        $readyAt = new DateTimeImmutable('2026-02-01T10:00:00+05:30');
        $availableAt = new DateTimeImmutable('2026-02-03T14:15:00+05:30');
        $window = OffboardingDownloadWindow::open(
            CanonicalIdentifier::generate(), $readyAt, $availableAt, true, true, true,
        );

        self::assertSame($readyAt, $window->packageReadyAt);
        self::assertSame($availableAt, $window->availableAt);
        self::assertSame('2026-03-05T14:15:00+05:30', $window->closesAt->format('Y-m-d\TH:i:sP'));
    }

    public function test_window_uses_an_explicit_contract_and_law_supported_duration(): void
    {
        $availableAt = new DateTimeImmutable('2026-02-03T14:15:00+05:30');
        $configuration = new OffboardingDownloadWindowConfiguration(
            45,
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            true,
        );
        $window = OffboardingDownloadWindow::open(
            CanonicalIdentifier::generate(), $availableAt->modify('-2 days'), $availableAt,
            true, true, true, $configuration,
        );

        self::assertSame('2026-03-20T14:15:00+05:30', $window->closesAt->format('Y-m-d\\TH:i:sP'));
    }

    public function test_unapproved_or_nonpositive_configured_duration_is_rejected(): void
    {
        foreach ([[0, true], [-1, true], [45, false]] as [$duration, $approved]) {
            try {
                new OffboardingDownloadWindowConfiguration(
                    $duration,
                    CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(),
                    $approved,
                );
                self::fail('An invalid offboarding window configuration was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_window_cannot_open_before_verified_package_readiness_or_authorized_availability(): void
    {
        $readyAt = new DateTimeImmutable('2026-02-03T00:00:00Z');
        foreach ([[false, true, true], [true, false, true], [true, true, false]] as [$verified, $authority, $available]) {
            try {
                OffboardingDownloadWindow::open(
                    CanonicalIdentifier::generate(), $readyAt, $readyAt,
                    $verified, $authority, $available,
                );
                self::fail('The offboarding window opened without all required gates.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Offboarding download window is not eligible to open.', $exception->getMessage());
            }
        }

        try {
            OffboardingDownloadWindow::open(
                CanonicalIdentifier::generate(), $readyAt, $readyAt->modify('-1 second'), true, true, true,
            );
            self::fail('The offboarding window opened before package readiness.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Offboarding download window is not eligible to open.', $exception->getMessage());
        }
    }

    public function test_elapsed_time_does_not_complete_window_when_access_was_unavailable(): void
    {
        $window = $this->window();
        $outcome = $window->evaluate(
            $window->closesAt->modify('+1 day'),
            $this->evidence($window, true, false),
        );

        self::assertSame(OffboardingWindowOutcome::AccessUnavailable, $outcome);
    }

    public function test_unverified_package_blocks_completion_and_deadline_is_inclusive(): void
    {
        $window = $this->window();
        self::assertSame(
            OffboardingWindowOutcome::PackageUnverified,
            $window->evaluate($window->closesAt, $this->evidence($window, false, true)),
        );
        self::assertSame(
            OffboardingWindowOutcome::NotElapsed,
            $window->evaluate($window->closesAt->modify('-1 second'), $this->evidence($window, true, true)),
        );
        self::assertSame(
            OffboardingWindowOutcome::CompletedForFurtherEvaluation,
            $window->evaluate($window->closesAt, $this->evidence($window, true, true)),
        );
    }

    public function test_completion_evidence_from_another_package_or_interval_is_not_applied(): void
    {
        $window = $this->window();
        $otherWindow = OffboardingDownloadWindow::open(
            CanonicalIdentifier::generate(), $window->packageReadyAt, $window->availableAt, true, true, true,
        );

        self::assertSame(
            OffboardingWindowOutcome::AccessUnavailable,
            $window->evaluate($window->closesAt, $this->evidence($otherWindow, true, true)),
        );
    }

    public function test_completion_evidence_must_reference_the_same_duration_configuration(): void
    {
        $availableAt = new DateTimeImmutable('2026-02-03T14:15:00+05:30');
        $window = OffboardingDownloadWindow::open(
            CanonicalIdentifier::generate(), $availableAt->modify('-2 days'), $availableAt,
            true, true, true,
            new OffboardingDownloadWindowConfiguration(
                45,
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
                true,
            ),
        );

        self::assertSame(
            OffboardingWindowOutcome::AccessUnavailable,
            $window->evaluate(
                $window->closesAt,
                new OffboardingWindowCompletionEvidence(
                    $window->packageId,
                    $window->packageReadyAt,
                    $window->availableAt,
                    $window->closesAt,
                    true,
                    true,
                ),
            ),
        );
    }

    private function window(): OffboardingDownloadWindow
    {
        $readyAt = new DateTimeImmutable('2026-02-01T00:00:00Z');

        return OffboardingDownloadWindow::open(
            CanonicalIdentifier::generate(), $readyAt, $readyAt, true, true, true,
        );
    }

    private function evidence(
        OffboardingDownloadWindow $window,
        bool $packageVerified,
        bool $availabilityMaintained,
    ): OffboardingWindowCompletionEvidence {
        return new OffboardingWindowCompletionEvidence(
            $window->packageId, $window->packageReadyAt, $window->availableAt, $window->closesAt,
            $packageVerified, $availabilityMaintained, $window->configurationId,
        );
    }
}
