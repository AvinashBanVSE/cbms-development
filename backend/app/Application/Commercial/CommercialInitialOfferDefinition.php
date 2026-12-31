<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Versioned, explicitly configured initial Trial terms for one commercial family
 * and Provider context. It contains no price or payment policy; the accepted
 * Trial entitlement subset must be present in its configured terms.
 */
final readonly class CommercialInitialOfferDefinition
{
    /** @param array<array-key,mixed> $acceptedTerms */
    public function __construct(
        public CommercialSubscriptionFamily $family,
        public ?string $providerReference,
        public string $commercialAccountReference,
        public string $commercialContextReference,
        public string $productReference,
        public int $productVersion,
        public array $acceptedTerms,
        public int $trialDurationSeconds,
        public string $userCapacityReference,
        public ?string $providerCustomerCapacityReference,
        public int $reservationSeconds,
        public DateTimeImmutable $effectiveFrom,
        public ?DateTimeImmutable $effectiveUntil,
    ) {
        foreach ([$commercialAccountReference, $commercialContextReference, $productReference, $userCapacityReference] as $reference) {
            self::reference($reference, 'Initial commercial offer reference');
        }
        if ($providerReference !== null) {
            self::reference($providerReference, 'Initial commercial Provider reference');
        }
        if ($providerCustomerCapacityReference !== null) {
            self::reference($providerCustomerCapacityReference, 'Initial Provider customer capacity reference');
        }
        if ($productVersion < 1 || $trialDurationSeconds < 1 || $reservationSeconds < 1
            || ($family === CommercialSubscriptionFamily::ServiceProvider && $providerReference !== null)
            || (($providerReference !== null) !== ($providerCustomerCapacityReference !== null))
            || ($effectiveUntil !== null && $effectiveUntil <= $effectiveFrom)) {
            throw new InvalidArgumentException('Initial commercial offer configuration is unavailable.');
        }

        // Reuse the accepted subscription-term validator without persisting a
        // placeholder subject; the real subject is bound by the resolver.
        try {
            $termEnd = $effectiveFrom->modify('+'.$trialDurationSeconds.' seconds');
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Initial commercial offer term is unavailable.', previous: $exception);
        }
        new CommercialSubscriptionDefinition($family, 'initial.offer.subject', $commercialAccountReference,
            $productReference, $productVersion, $acceptedTerms, $effectiveFrom, $termEnd);
    }

    /** @param array<string,mixed> $value */
    public static function fromArray(array $value): self
    {
        $providerReference = $value['provider_reference'] ?? null;
        $providerCapacityReference = $value['provider_customer_capacity_reference'] ?? null;
        $effectiveUntilValue = $value['effective_until'] ?? null;
        $keys = ['family', 'provider_reference', 'commercial_account_reference', 'commercial_context_reference',
            'product_reference', 'product_version', 'accepted_terms', 'trial_duration_seconds',
            'user_capacity_reference', 'provider_customer_capacity_reference', 'reservation_seconds',
            'effective_from', 'effective_until'];
        if (array_diff(array_keys($value), $keys) !== [] || count($value) !== count($keys)
            || ! is_string($value['family'] ?? null)
            || CommercialSubscriptionFamily::tryFrom($value['family']) === null
            || ($providerReference !== null && ! is_string($providerReference))
            || ! is_string($value['commercial_account_reference'] ?? null)
            || ! is_string($value['commercial_context_reference'] ?? null)
            || ! is_string($value['product_reference'] ?? null)
            || ! is_int($value['product_version'] ?? null)
            || ! is_array($value['accepted_terms'] ?? null) || count($value['accepted_terms']) === 0
            || ! is_int($value['trial_duration_seconds'] ?? null)
            || ! is_string($value['user_capacity_reference'] ?? null)
            || ($providerCapacityReference !== null && ! is_string($providerCapacityReference))
            || ! is_int($value['reservation_seconds'] ?? null)
            || ! is_string($value['effective_from'] ?? null)
            || ($effectiveUntilValue !== null && ! is_string($effectiveUntilValue))) {
            throw new InvalidArgumentException('Initial commercial offer configuration is unavailable.');
        }
        $effectiveFromValue = $value['effective_from'];
        try {
            $effectiveFrom = CommercialInstant::parse($effectiveFromValue);
            $effectiveUntil = $effectiveUntilValue === null ? null : CommercialInstant::parse($effectiveUntilValue);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Initial commercial offer effective period is unavailable.', previous: $exception);
        }

        return new self(CommercialSubscriptionFamily::from($value['family']), $providerReference,
            $value['commercial_account_reference'], $value['commercial_context_reference'], $value['product_reference'],
            $value['product_version'], $value['accepted_terms'], $value['trial_duration_seconds'],
            $value['user_capacity_reference'], $providerCapacityReference,
            $value['reservation_seconds'], $effectiveFrom, $effectiveUntil);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'family' => $this->family->value,
            'provider_reference' => $this->providerReference,
            'commercial_account_reference' => $this->commercialAccountReference,
            'commercial_context_reference' => $this->commercialContextReference,
            'product_reference' => $this->productReference,
            'product_version' => $this->productVersion,
            'accepted_terms' => $this->acceptedTerms,
            'trial_duration_seconds' => $this->trialDurationSeconds,
            'user_capacity_reference' => $this->userCapacityReference,
            'provider_customer_capacity_reference' => $this->providerCustomerCapacityReference,
            'reservation_seconds' => $this->reservationSeconds,
            'effective_from' => CommercialInstant::encode($this->effectiveFrom),
            'effective_until' => $this->effectiveUntil === null ? null : CommercialInstant::encode($this->effectiveUntil),
        ];
    }

    private static function reference(string $value, string $label): void
    {
        if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $value) !== 1) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
    }
}
