<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Authorization\RoleOwner;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact typed identity and references for one non-serving provider configuration Draft. */
final readonly class ProviderConfigurationDraft
{
    /** @param array<string,mixed> $details */
    public function __construct(
        public ProviderConfigurationKind $kind,
        public RoleOwner $owner,
        public RoleOwner $context,
        public string $semanticKey,
        public ?ProviderChannel $channel,
        public ?string $purpose,
        public ?CanonicalIdentifier $providerDefinition,
        public ?CanonicalIdentifier $connection,
        public ?CanonicalIdentifier $senderIdentity,
        public ?CanonicalIdentifier $externalRegistration,
        public array $details,
        public ?CanonicalIdentifier $channelContractVersion = null,
        public ?int $channelContractRevision = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.:@-]{0,149}$/D', $semanticKey) !== 1) {
            throw new InvalidArgumentException('Invalid provider configuration identity.');
        }
        if ($purpose !== null && preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            throw new InvalidArgumentException('Invalid provider configuration purpose.');
        }
        $this->assertDetails($details);
        $this->assertShape();
    }

    private function assertShape(): void
    {
        $valid = match ($this->kind) {
            ProviderConfigurationKind::ProviderDefinition => $this->owner->type === 'main'
                && $this->context->type === 'main' && $this->owner->id->value === $this->context->id->value
                && $this->channel === null && $this->purpose === null && $this->providerDefinition === null
                && $this->connection === null && $this->senderIdentity === null && $this->externalRegistration === null
                && $this->channelContractVersion === null && $this->channelContractRevision === null
                && $this->hasExactKeys(['adapter_identity', 'adapter_version'])
                && is_string($this->details['adapter_identity']) && is_int($this->details['adapter_version']),
            ProviderConfigurationKind::ProviderConnection => $this->providerDefinition !== null
                && $this->channel === null && $this->purpose === null && $this->connection === null
                && $this->senderIdentity === null && $this->externalRegistration === null
                && $this->channelContractVersion === null && $this->channelContractRevision === null
                && $this->hasExactKeys(['credential_generation', 'credential_reference', 'external_account_reference'])
                && $this->hasStringValue('external_account_reference')
                && $this->hasStringValue('credential_reference')
                && is_int($this->details['credential_generation']) && $this->details['credential_generation'] > 0,
            ProviderConfigurationKind::SenderIdentity => $this->providerDefinition === null
                && $this->connection !== null && $this->channel !== null && $this->purpose !== null
                && $this->senderIdentity === null && $this->externalRegistration === null
                && $this->channelContractVersion === null && $this->channelContractRevision === null
                && ($this->channel === ProviderChannel::Email
                    ? $this->hasEmailSenderDetails()
                    : $this->hasStringDetail('external_identity_reference')),
            ProviderConfigurationKind::ExternalRegistration => $this->providerDefinition === null
                && $this->connection !== null && $this->channel !== null && $this->purpose !== null
                && $this->externalRegistration === null && $this->channelContractVersion === null
                && $this->channelContractRevision === null
                && $this->hasStringDetail('registration_reference'),
            ProviderConfigurationKind::Route => $this->providerDefinition === null
                && $this->connection !== null && $this->senderIdentity !== null
                && $this->channel !== null && $this->purpose !== null && $this->channelContractVersion !== null
                && $this->channelContractRevision !== null && $this->channelContractRevision > 0,
        };
        if (! $valid) {
            throw new InvalidArgumentException('Invalid typed provider configuration Draft.');
        }
        if ($this->kind === ProviderConfigurationKind::Route && ! $this->hasExactKeys(['priority'])) {
            throw new InvalidArgumentException('Invalid typed provider route Draft.');
        }
        if ($this->kind === ProviderConfigurationKind::Route
            && (! is_int($this->details['priority'] ?? null) || $this->details['priority'] < 1)) {
            throw new InvalidArgumentException('Invalid typed provider route Draft.');
        }
    }

    private function hasStringDetail(string $key): bool
    {
        return $this->hasExactKeys([$key])
            && $this->hasStringValue($key);
    }

    private function hasEmailSenderDetails(): bool
    {
        $name = $this->details['display_name'] ?? null;

        return $this->hasExactKeys(['display_name', 'email_address', 'external_identity_reference'])
            && $this->hasStringValue('external_identity_reference')
            && EmailEndpointValidator::accepts($this->details['email_address'] ?? null)
            && is_string($name) && $name !== '' && $name === trim($name)
            && mb_strlen($name) <= 150 && mb_check_encoding($name, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1;
    }

    private function hasStringValue(string $key): bool
    {
        return is_string($this->details[$key] ?? null)
            && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->details[$key]) === 1;
    }

    /** @param list<string> $keys */
    private function hasExactKeys(array $keys): bool
    {
        $actual = array_keys($this->details);
        sort($actual);
        sort($keys);

        return $actual === $keys;
    }

    /** @param array<array-key,mixed> $details */
    public static function validateSafeDetails(array $details): void
    {
        self::assertSafeValue($details);
    }

    /** @param array<array-key,mixed> $value */
    private function assertDetails(array $value): void
    {
        self::assertSafeValue($value);
    }

    /** @param array<array-key,mixed> $value */
    private static function assertSafeValue(array $value): void
    {
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                // Keep the application boundary consistent with PostgreSQL's persisted
                // guard: normalized ASCII lookalikes must not hide protected key names.
                if (! mb_check_encoding($key, 'UTF-8') || strlen($key) !== mb_strlen($key, 'UTF-8')) {
                    throw new InvalidArgumentException('Invalid provider configuration detail key.');
                }
                if (self::containsProtectedKey($key)) {
                    throw new InvalidArgumentException('Protected provider material is not accepted in configuration metadata.');
                }
            }
            if (is_array($item)) {
                self::assertSafeValue($item);
            } elseif (! is_string($item) && ! is_int($item) && ! is_bool($item) && $item !== null) {
                throw new InvalidArgumentException('Invalid provider configuration detail.');
            } elseif (is_string($item)) {
                if (! mb_check_encoding($item, 'UTF-8')) {
                    throw new InvalidArgumentException('Invalid provider configuration detail.');
                }
                if (preg_match('/[a-z][a-z0-9+.-]*:\/\//i', $item) === 1) {
                    throw new InvalidArgumentException('Provider endpoints are not accepted in configuration metadata.');
                }
            }
        }
    }

    private static function containsProtectedKey(string $key): bool
    {
        $compact = preg_replace('/[^a-zA-Z0-9]+/', '', strtolower($key));
        if (! is_string($compact)) {
            return true;
        }
        if (in_array($key, ['credential_reference', 'credential_generation'], true)) {
            return false;
        }

        foreach (['auth', 'bearer', 'credential', 'endpoint', 'password', 'secret', 'token', 'webhook',
            'apikey', 'accesskey', 'privatekey'] as $protected) {
            if (str_contains($compact, $protected)) {
                return true;
            }
        }

        return false;
    }
}
