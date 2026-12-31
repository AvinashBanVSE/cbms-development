<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Fails closed unless the attempt's exact provider configuration remains active and qualified. */
final readonly class DatabaseNotificationProviderRouteDispatchAdmission implements NotificationProviderRouteDispatchAdmission
{
    public function __construct(private ProviderAdapterRegistry $adapters) {}

    /**
     * @param array{
     *     channel:string,purpose:string,route_reference:string,route_version:int,route_context_kind:string,
     *     route_context_id:string,connection_reference:string,connection_version:int,credential_reference:string,
     *     credential_generation:int,sender_identity_reference:string,adapter_identity:string,adapter_version:int
     * } $snapshot
     */
    public function assertCurrent(array $snapshot, ?ProviderEmailSubmission $submission = null): void
    {
        if (DB::transactionLevel() < 1 || $snapshot['channel'] !== ProviderChannel::Email->value) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }

        $configurationContext = match ($snapshot['route_context_kind']) {
            'main' => 'main',
            'provider' => 'provider',
            'customer' => 'organization',
            default => throw new InvalidArgumentException('Notification provider route admission is unavailable.'),
        };
        $route = $this->configuration($snapshot['route_reference'], ProviderConfigurationKind::Route);
        if ($route->state !== ProviderConfigurationState::Active->value
            || (int) $route->version !== $snapshot['route_version']
            || $route->channel !== $snapshot['channel'] || $route->purpose !== $snapshot['purpose']
            || $route->context_kind !== $configurationContext || $route->context_id !== $snapshot['route_context_id']
            || $route->connection_id !== $snapshot['connection_reference']
            || ! is_string($route->sender_identity_id)
            || ! is_string($route->channel_contract_version_id)
            || ! is_numeric($route->channel_contract_revision)) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }

        $connection = $this->configuration($snapshot['connection_reference'], ProviderConfigurationKind::ProviderConnection);
        if ($connection->state !== ProviderConfigurationState::Active->value
            || (int) $connection->version !== $snapshot['connection_version']) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        $connectionDetails = $this->decodeObject($connection->details);
        if (($connectionDetails['credential_reference'] ?? null) !== $snapshot['credential_reference']
            || ($connectionDetails['credential_generation'] ?? null) !== $snapshot['credential_generation']
            || ! is_string($connection->provider_definition_id)) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        $definition = $this->configuration($connection->provider_definition_id, ProviderConfigurationKind::ProviderDefinition);
        if ($definition->state !== ProviderConfigurationState::Active->value) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        $definitionDetails = $this->decodeObject($definition->details);
        $identity = $definitionDetails['identity'] ?? null;
        $version = $definitionDetails['version'] ?? null;
        if (! is_string($identity) || ! is_int($version)
            || $identity !== $snapshot['adapter_identity'] || $version !== $snapshot['adapter_version']) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        $adapter = $this->adapters->requireCapability(
            $identity, $version, ProviderChannel::Email, ProviderAdapterCapability::Dispatch,
        );

        $sender = $this->configuration($route->sender_identity_id, ProviderConfigurationKind::SenderIdentity);
        $senderDetails = $this->decodeObject($sender->details);
        if ($sender->state !== ProviderConfigurationState::Active->value
            || $sender->connection_id !== $connection->id || $sender->channel !== $snapshot['channel']
            || $sender->purpose !== $snapshot['purpose']
            || ($senderDetails['external_identity_reference'] ?? null) !== $snapshot['sender_identity_reference']
            || ($submission !== null && (($senderDetails['email_address'] ?? null) !== $submission->senderAddress
                || ($senderDetails['display_name'] ?? null) !== $submission->senderName))) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }

        $routeEvidence = $this->currentQualification($route->id, (int) $route->version,
            ProviderChannel::Email, $snapshot['purpose'], null);
        $this->requireComponentQualification($connection, ProviderChannel::Email, $snapshot['purpose'],
            $routeEvidence->external_environment);
        $this->requireComponentQualification($sender, ProviderChannel::Email, $snapshot['purpose'],
            $routeEvidence->external_environment);

        $registrationRequired = ! $adapter->externalRegistrationIsNotApplicable(ProviderChannel::Email, $snapshot['purpose']);
        if ($route->external_registration_id === null && $registrationRequired) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        if (is_string($route->external_registration_id)) {
            $registration = $this->configuration($route->external_registration_id, ProviderConfigurationKind::ExternalRegistration);
            if ($registration->state !== ProviderConfigurationState::Active->value
                || $registration->connection_id !== $connection->id
                || $registration->channel !== $snapshot['channel'] || $registration->purpose !== $snapshot['purpose']
                || ($registration->sender_identity_id !== null && $registration->sender_identity_id !== $sender->id)) {
                throw new InvalidArgumentException('Notification provider route admission is unavailable.');
            }
            $this->currentQualification($registration->id, (int) $registration->version, ProviderChannel::Email,
                $snapshot['purpose'], $routeEvidence->external_environment);
        }

        $this->requireCurrentChannelContract($route, $routeEvidence->external_environment, $snapshot['purpose']);
    }

    private function requireCurrentChannelContract(object $route, string $environment, string $purpose): void
    {
        /** @var object{id:string,catalogue_id:string,revision:int|string}|null $contract */
        $contract = DB::table('communication_channel_contract_versions')
            ->where('id', $route->channel_contract_version_id)
            ->where('revision', (int) $route->channel_contract_revision)
            ->where('state', ChannelContractVersionState::Published->value)
            ->sharedLock()->first(['id', 'catalogue_id', 'revision']);
        if ($contract === null || ! DB::table('communication_channel_catalogues')
            ->where('id', $contract->catalogue_id)->where('channel', ProviderChannel::Email->value)
            ->where('state', ChannelCatalogueState::Active->value)->sharedLock()->exists()) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        /** @var object{
         *     contract_version_id:string,contract_revision:int|string,generation:int|string,
         *     qualification_evidence_id:?string,qualification_environment:?string,qualification_purpose:?string
         * }|null $selection
         */
        $selection = DB::table('communication_channel_effective_contracts')->where('catalogue_id', $contract->catalogue_id)
            ->sharedLock()->first(['contract_version_id', 'contract_revision', 'generation', 'qualification_evidence_id',
                'qualification_environment', 'qualification_purpose']);
        if ($selection === null || $selection->contract_version_id !== $contract->id
            || (int) $selection->contract_revision !== (int) $contract->revision
            || ! is_string($selection->qualification_evidence_id)
            || $selection->qualification_environment !== $environment || $selection->qualification_purpose !== $purpose) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        (new ChannelQualificationEvidenceResolver($this->adapters))->requireCurrent(
            CanonicalIdentifier::fromString($selection->qualification_evidence_id),
            CanonicalIdentifier::fromString($contract->catalogue_id), CanonicalIdentifier::fromString($contract->id),
            (int) $contract->revision, (int) $selection->generation, ProviderChannel::Email, $environment, $purpose,
        );
    }

    /** @param object{id:string,version:int|string,state:string} $component */
    private function requireComponentQualification(
        object $component,
        ProviderChannel $channel,
        string $purpose,
        string $environment,
    ): void {
        if ($component->state !== ProviderConfigurationState::Active->value) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        $this->currentQualification($component->id, (int) $component->version, $channel, $purpose, $environment);
    }

    /** @return object{id:string,external_environment:string} */
    private function currentQualification(
        string $configuration,
        int $version,
        ProviderChannel $channel,
        string $purpose,
        ?string $environment,
    ): object {
        $query = DB::table('communication_provider_configuration_qualification_evidence')
            ->where('configuration_id', $configuration)->where('configuration_version', $version)
            ->where('channel', $channel->value)->where('purpose', $purpose)
            ->where('actual_result', ChannelQualificationResult::Qualified->value)
            ->where('checked_at', '<=', CarbonImmutable::now())->where('recheck_at', '>', CarbonImmutable::now());
        if ($environment !== null) {
            $query->where('external_environment', $environment);
        }
        /** @var string|null $latest */
        $latest = (clone $query)->max('checked_at');
        if (! is_string($latest)) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        $rows = (clone $query)->where('checked_at', $latest)->get(['id', 'external_environment']);
        if ($rows->count() !== 1) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        /** @var object{id:string,external_environment:string}|null $evidence */
        $evidence = $rows->first();
        if ($evidence === null) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }
        $resolver = new ProviderConfigurationQualificationEvidenceResolver($this->adapters);
        $resolver->requireCurrent(CanonicalIdentifier::fromString($evidence->id), CanonicalIdentifier::fromString($configuration));

        return $evidence;
    }

    /**
     * @return object{
     *     id:string,configuration_type:string,owner_kind:string,owner_id:string,context_kind:string,context_id:string,
     *     semantic_key:string,channel:?string,purpose:?string,provider_definition_id:?string,connection_id:?string,
     *     sender_identity_id:?string,external_registration_id:?string,channel_contract_version_id:?string,
     *     channel_contract_revision:int|string|null,state:string,version:int|string,details:mixed
     * }
     */
    private function configuration(string $id, ProviderConfigurationKind $kind): object
    {
        $row = DB::table('communication_provider_configurations')->where('id', $id)
            ->where('configuration_type', $kind->value)->sharedLock()->first();
        if ($row === null) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private function decodeObject(mixed $value): array
    {
        try {
            $decoded = is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value;
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.', previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Notification provider route admission is unavailable.');
        }

        return $decoded;
    }
}
