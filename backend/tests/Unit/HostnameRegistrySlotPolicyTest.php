<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\Hostname\HostnameMappingOwner;
use App\Domain\Hostname\HostnameMappingRegistration;
use App\Domain\Hostname\HostnameMappingSlot;
use App\Domain\Hostname\HostnameMappingState;
use App\Domain\Hostname\HostnameRegistrySlotPolicy;
use App\Domain\Hostname\NormalizedHostname;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class HostnameRegistrySlotPolicyTest extends TestCase
{
    private function id(): CanonicalIdentifier
    {
        return CanonicalIdentifier::generate();
    }

    private function owner(?BusinessKind $kind = null): HostnameMappingOwner
    {
        return new HostnameMappingOwner($this->id(), $kind ?? BusinessKind::Organization);
    }

    private function registration(
        HostnameMappingOwner $owner,
        string $hostname,
        HostnameMappingSlot $slot = HostnameMappingSlot::Primary,
        HostnameMappingState $state = HostnameMappingState::Active,
        bool $wasEverActive = true,
        ?CanonicalIdentifier $replacesMappingId = null,
    ): HostnameMappingRegistration {
        return new HostnameMappingRegistration(
            $this->id(),
            $owner,
            NormalizedHostname::fromInput($hostname),
            $slot,
            $state,
            1,
            $wasEverActive,
            $replacesMappingId,
        );
    }

    public function test_only_sub_portals_and_organizations_can_own_custom_hostnames(): void
    {
        foreach ([BusinessKind::Provider, BusinessKind::Organization] as $kind) {
            self::assertSame($kind, $this->owner($kind)->kind);
        }

        foreach ([BusinessKind::Distributor, BusinessKind::Shop] as $kind) {
            try {
                $this->owner($kind);
                self::fail('A unit entity was allowed to own a custom hostname.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }

    public function test_non_released_hostnames_are_globally_reserved_and_released_hosts_are_reclaimable(): void
    {
        $first = $this->owner();
        $other = $this->owner();
        $registration = $this->registration($first, 'Example.com.');
        try {
            HostnameRegistrySlotPolicy::assertHostnameAvailable(
                NormalizedHostname::fromInput('example.com'),
                [$registration],
            );
            self::fail('A canonical duplicate hostname was available.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        HostnameRegistrySlotPolicy::assertHostnameAvailable(
            $registration->hostname,
            [$this->registration($other, 'example.com', HostnameMappingSlot::Primary, HostnameMappingState::Released)],
        );
    }

    public function test_primary_reservation_is_exclusive_until_its_release_completes(): void
    {
        $owner = $this->owner();
        HostnameRegistrySlotPolicy::assertCanReservePrimary($owner, []);
        foreach ([HostnameMappingState::Releasing, HostnameMappingState::Failed, HostnameMappingState::Suspended] as $state) {
            try {
                HostnameRegistrySlotPolicy::assertCanReservePrimary($owner, [
                    $this->registration($owner, 'primary.example', HostnameMappingSlot::Primary, $state),
                ]);
                self::fail('A non-released primary did not reserve its owner slot.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }

    public function test_replacement_slot_requires_an_exact_primary_binding(): void
    {
        $owner = $this->owner();

        try {
            $this->registration($owner, 'untracked-active.example', HostnameMappingSlot::Primary, HostnameMappingState::Active, false);
            self::fail('An Active mapping was allowed to lack activation history.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        try {
            $this->registration(
                $owner,
                'candidate.example',
                HostnameMappingSlot::ReplacementCandidate,
                HostnameMappingState::Ready,
                false,
            );
            self::fail('An unbound replacement candidate was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        $selfId = $this->id();
        try {
            new HostnameMappingRegistration(
                $selfId,
                $owner,
                NormalizedHostname::fromInput('self-replacement.example'),
                HostnameMappingSlot::ReplacementCandidate,
                HostnameMappingState::Ready,
                1,
                false,
                $selfId,
            );
            self::fail('A replacement candidate was allowed to replace itself.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        $primary = $this->registration($owner, 'primary.example');
        $candidate = $this->registration(
            $owner,
            'candidate.example',
            HostnameMappingSlot::ReplacementCandidate,
            HostnameMappingState::Ready,
            false,
            $primary->id,
        );
        HostnameRegistrySlotPolicy::assertCanReserveReplacement($owner, [$primary], $candidate);
    }

    public function test_replacement_requires_one_eligible_primary_and_never_stacks_candidates(): void
    {
        $owner = $this->owner();
        $primary = $this->registration($owner, 'primary.example');
        $candidate = $this->registration(
            $owner,
            'candidate.example',
            HostnameMappingSlot::ReplacementCandidate,
            HostnameMappingState::Ready,
            false,
            $primary->id,
        );
        HostnameRegistrySlotPolicy::assertCanReserveReplacement($owner, [$primary], $candidate);

        $duplicateHostCandidate = $this->registration(
            $owner,
            'primary.example',
            HostnameMappingSlot::ReplacementCandidate,
            HostnameMappingState::Ready,
            false,
            $primary->id,
        );
        try {
            HostnameRegistrySlotPolicy::assertCanReserveReplacement($owner, [$primary], $duplicateHostCandidate);
            self::fail('A replacement candidate reused the current primary hostname.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('distinct hostname', $exception->getMessage());
        }

        $suspendedPrimary = $this->registration(
            $owner,
            'primary.example',
            HostnameMappingSlot::Primary,
            HostnameMappingState::Suspended,
            true,
        );
        $suspendedCandidate = $this->registration(
            $owner,
            'candidate-after-suspension.example',
            HostnameMappingSlot::ReplacementCandidate,
            HostnameMappingState::Ready,
            false,
            $suspendedPrimary->id,
        );
        HostnameRegistrySlotPolicy::assertCanReserveReplacement($owner, [$suspendedPrimary], $suspendedCandidate);

        $wrongPrimaryCandidate = $this->registration(
            $owner,
            'wrong-primary.example',
            HostnameMappingSlot::ReplacementCandidate,
            HostnameMappingState::Ready,
            false,
            $this->id(),
        );
        try {
            HostnameRegistrySlotPolicy::assertCanReserveReplacement($owner, [$primary], $wrongPrimaryCandidate);
            self::fail('A replacement candidate for another primary was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('exact existing primary', $exception->getMessage());
        }

        foreach ([
            [$primary, $candidate],
            [$this->registration($owner, 'failed.example', HostnameMappingSlot::Primary, HostnameMappingState::Failed), $candidate],
            [$this->registration($owner, 'suspended.example', HostnameMappingSlot::Primary, HostnameMappingState::Suspended, false), $candidate],
        ] as $existing) {
            try {
                HostnameRegistrySlotPolicy::assertCanReserveReplacement($owner, $existing, $candidate);
                self::fail('Invalid or stacked replacement candidate was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }
}
