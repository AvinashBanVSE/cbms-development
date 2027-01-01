<?php

declare(strict_types=1);

namespace App\Domain\Hostname;

use InvalidArgumentException;

/** Domain checks for exact-host uniqueness and one-primary/one-candidate owner slots. */
final class HostnameRegistrySlotPolicy
{
    /** @param list<HostnameMappingRegistration> $registry */
    public static function assertHostnameAvailable(NormalizedHostname $hostname, array $registry): void
    {
        foreach ($registry as $registration) {
            self::requireRegistration($registration);
            if ($registration->state !== HostnameMappingState::Released &&
                $registration->hostname->equals($hostname)) {
                throw new InvalidArgumentException('Hostname already has a non-released registry reservation.');
            }
        }
    }

    /** @param list<HostnameMappingRegistration> $ownedMappings */
    public static function assertCanReservePrimary(HostnameMappingOwner $owner, array $ownedMappings): void
    {
        foreach ($ownedMappings as $registration) {
            self::requireRegistration($registration);
            if ($registration->owner->isSameEntity($owner) && $registration->state !== HostnameMappingState::Released) {
                throw new InvalidArgumentException('Owner already has a non-released primary or replacement slot.');
            }
        }
    }

    /** @param list<HostnameMappingRegistration> $ownedMappings */
    public static function assertCanReserveReplacement(
        HostnameMappingOwner $owner,
        array $ownedMappings,
        HostnameMappingRegistration $candidate,
    ): void {
        if (! $candidate->owner->isSameEntity($owner) || $candidate->slot !== HostnameMappingSlot::ReplacementCandidate ||
            $candidate->state === HostnameMappingState::Active || $candidate->state === HostnameMappingState::Released) {
            throw new InvalidArgumentException('Replacement candidate must be non-serving and bound to the exact owner.');
        }

        $primaries = [];
        foreach ($ownedMappings as $registration) {
            self::requireRegistration($registration);
            if (! $registration->owner->isSameEntity($owner) || $registration->state === HostnameMappingState::Released) {
                continue;
            }
            if ($registration->slot === HostnameMappingSlot::Primary) {
                $primaries[] = $registration;
            } elseif ($registration->slot === HostnameMappingSlot::ReplacementCandidate) {
                throw new InvalidArgumentException('Owner already has a non-released replacement candidate.');
            }
        }

        if (count($primaries) !== 1) {
            throw new InvalidArgumentException('Replacement requires exactly one existing primary mapping.');
        }

        $primary = $primaries[0];
        if ($candidate->replacesMappingId?->value !== $primary->id->value) {
            throw new InvalidArgumentException('Replacement candidate must name the exact existing primary mapping.');
        }
        if ($candidate->hostname->equals($primary->hostname)) {
            throw new InvalidArgumentException('Replacement candidate must use a distinct hostname.');
        }

        if ($primary->state === HostnameMappingState::Active) {
            return;
        }
        if ($primary->state === HostnameMappingState::Suspended && $primary->wasEverActive) {
            return;
        }

        throw new InvalidArgumentException('Replacement requires an Active or formerly active Suspended primary.');
    }

    private static function requireRegistration(mixed $registration): void
    {
        if (! $registration instanceof HostnameMappingRegistration) {
            throw new InvalidArgumentException('Hostname registry snapshot is invalid.');
        }
    }
}
