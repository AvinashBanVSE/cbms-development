<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Resolves active, independently qualified Email routes; it never dispatches or changes route state. */
final readonly class DatabaseNotificationProviderRouteResolver implements NotificationProviderRouteResolver
{
    public function __construct(
        private NotificationProviderRouteDispatchAdmission $admission,
        private ProviderRouteSelector $selector = new ProviderRouteSelector,
    ) {}

    public function resolve(
        ProviderChannel $channel,
        string $purpose,
        string $contextKind,
        CanonicalIdentifier $contextId,
    ): ProviderRouteSelectionCandidate {
        if (DB::transactionLevel() < 1 || $channel !== ProviderChannel::Email
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1
            || ! in_array($contextKind, ['main', 'provider', 'customer'], true)) {
            throw new InvalidArgumentException('Notification provider route is unavailable.');
        }
        $configurationContext = match ($contextKind) {
            'main' => 'main',
            'provider' => 'provider',
            'customer' => 'organization',
        };

        $routes = DB::table('communication_provider_configurations')
            ->where('configuration_type', ProviderConfigurationKind::Route->value)
            ->where('state', ProviderConfigurationState::Active->value)
            ->where('channel', $channel->value)
            ->where('purpose', $purpose)
            ->where('context_kind', $configurationContext)
            ->where('context_id', $contextId->value)
            ->sharedLock()->orderBy('id')
            ->get([
                'id', 'connection_id', 'sender_identity_id', 'context_kind', 'context_id',
                'channel', 'purpose', 'state', 'version', 'details',
            ]);

        $eligible = [];
        foreach ($routes as $route) {
            try {
                $eligible[] = $this->admitCandidate($route, $channel, $purpose, $contextKind, $contextId);
            } catch (InvalidArgumentException) {
                // An incomplete, stale or unqualified configured route is not eligible.
            }
        }

        return $this->selector->select($eligible, $channel, $purpose, $contextKind, $contextId);
    }

    private function admitCandidate(
        object $route,
        ProviderChannel $channel,
        string $purpose,
        string $contextKind,
        CanonicalIdentifier $contextId,
    ): ProviderRouteSelectionCandidate {
        $routeId = DatabaseRow::string($route, 'id');
        $routeVersion = DatabaseRow::integer($route, 'version');
        $connectionId = DatabaseRow::nullableString($route, 'connection_id');
        $senderId = DatabaseRow::nullableString($route, 'sender_identity_id');
        if ($connectionId === null || $senderId === null
            || DatabaseRow::string($route, 'context_kind') !== self::configurationContext($contextKind)
            || DatabaseRow::string($route, 'context_id') !== $contextId->value
            || DatabaseRow::string($route, 'channel') !== $channel->value
            || DatabaseRow::string($route, 'purpose') !== $purpose
            || DatabaseRow::string($route, 'state') !== ProviderConfigurationState::Active->value) {
            throw new InvalidArgumentException('Notification provider route is unavailable.');
        }

        $routeDetails = $this->details(DatabaseRow::value($route, 'details'));
        $priority = $routeDetails['priority'] ?? null;
        if (! is_int($priority) || $priority < 1) {
            throw new InvalidArgumentException('Notification provider route priority is unavailable.');
        }

        $connection = $this->configuration($connectionId, ProviderConfigurationKind::ProviderConnection);
        $connectionDetails = $this->details(DatabaseRow::value($connection, 'details'));
        $credentialReference = $connectionDetails['credential_reference'] ?? null;
        $credentialGeneration = $connectionDetails['credential_generation'] ?? null;
        $providerDefinitionId = DatabaseRow::nullableString($connection, 'provider_definition_id');
        if (! is_string($credentialReference) || ! is_int($credentialGeneration)
            || $providerDefinitionId === null) {
            throw new InvalidArgumentException('Notification provider route is unavailable.');
        }
        $definition = $this->configuration($providerDefinitionId, ProviderConfigurationKind::ProviderDefinition);
        $definitionDetails = $this->details(DatabaseRow::value($definition, 'details'));
        $adapterIdentity = $definitionDetails['identity'] ?? null;
        $adapterVersion = $definitionDetails['version'] ?? null;
        if (! is_string($adapterIdentity) || ! is_int($adapterVersion)) {
            throw new InvalidArgumentException('Notification provider route is unavailable.');
        }

        $sender = $this->configuration($senderId, ProviderConfigurationKind::SenderIdentity);
        $senderDetails = $this->details(DatabaseRow::value($sender, 'details'));
        $senderIdentityReference = $senderDetails['external_identity_reference'] ?? null;
        if (! is_string($senderIdentityReference)) {
            throw new InvalidArgumentException('Notification provider route is unavailable.');
        }

        $this->admission->assertCurrent([
            'channel' => $channel->value,
            'purpose' => $purpose,
            'route_reference' => $routeId,
            'route_version' => $routeVersion,
            'route_context_kind' => $contextKind,
            'route_context_id' => $contextId->value,
            'connection_reference' => $connectionId,
            'connection_version' => DatabaseRow::integer($connection, 'version'),
            'credential_reference' => $credentialReference,
            'credential_generation' => $credentialGeneration,
            'sender_identity_reference' => $senderIdentityReference,
            'adapter_identity' => $adapterIdentity,
            'adapter_version' => $adapterVersion,
        ]);

        return new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::fromString($routeId),
            $channel,
            $purpose,
            $contextKind,
            $contextId,
            $priority,
            $routeVersion,
            CanonicalIdentifier::fromString($connectionId),
            DatabaseRow::integer($connection, 'version'),
            $credentialReference,
            $credentialGeneration,
            $senderIdentityReference,
        );
    }

    private function configuration(string $id, ProviderConfigurationKind $kind): object
    {
        $row = DB::table('communication_provider_configurations')->where('id', $id)
            ->where('configuration_type', $kind->value)
            ->where('state', ProviderConfigurationState::Active->value)
            ->sharedLock()->first();
        if ($row === null) {
            throw new InvalidArgumentException('Notification provider route is unavailable.');
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private function details(mixed $value): array
    {
        try {
            $decoded = is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value;
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Notification provider route is unavailable.', previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Notification provider route is unavailable.');
        }

        return $decoded;
    }

    private static function configurationContext(string $contextKind): string
    {
        return match ($contextKind) {
            'main' => 'main',
            'provider' => 'provider',
            'customer' => 'organization',
            default => throw new InvalidArgumentException('Notification provider route is unavailable.'),
        };
    }
}
