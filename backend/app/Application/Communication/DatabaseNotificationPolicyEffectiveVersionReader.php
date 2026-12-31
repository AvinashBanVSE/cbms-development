<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Authorization\RoleOwner;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Reads the exact active policy selection under row locks for notification event processing. */
final readonly class DatabaseNotificationPolicyEffectiveVersionReader implements NotificationPolicyEffectiveVersionReader
{
    public function activeForEvent(
        CanonicalIdentifier $eventDefinition,
        int $eventDefinitionRevision,
        string $purpose,
    ): array {
        if ($eventDefinitionRevision < 1 || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            throw new InvalidArgumentException('Notification event policy selection is unavailable.');
        }

        return DB::transaction(function () use ($eventDefinition, $eventDefinitionRevision, $purpose): array {
            $policies = DB::table('communication_notification_policies')
                ->where('event_definition_id', $eventDefinition->value)
                ->where('event_definition_revision', $eventDefinitionRevision)
                ->where('purpose', $purpose)
                ->where('state', NotificationPolicyState::Active->value)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $selections = [];
            foreach ($policies as $policy) {
                $selections[] = $this->currentForPolicy(
                    CanonicalIdentifier::fromString(DatabaseRow::string($policy, 'id')),
                );
            }

            return $selections;
        }, 3);
    }

    public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
    {
        return DB::transaction(function () use ($policy): NotificationPolicyRuntimeSelection {
            $logical = DB::table('communication_notification_policies')->where('id', $policy->value)
                ->lockForUpdate()->first(['id', 'event_definition_id', 'event_definition_revision', 'purpose',
                    'applicability', 'governance_mode', 'owner_kind', 'owner_reference', 'state', 'revision']);
            if ($logical === null || DatabaseRow::string($logical, 'state') !== NotificationPolicyState::Active->value) {
                throw new InvalidArgumentException('Active notification policy is unavailable.');
            }
            if (DatabaseRow::value($logical, 'owner_kind') === null || DatabaseRow::value($logical, 'owner_reference') === null) {
                throw new InvalidArgumentException('Active notification policy owner binding is unavailable.');
            }
            try {
                $owner = new RoleOwner(DatabaseRow::string($logical, 'owner_kind'),
                    CanonicalIdentifier::fromString(DatabaseRow::string($logical, 'owner_reference')));
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Active notification policy owner binding is unavailable.', previous: $exception);
            }

            $effective = DB::table('communication_notification_policy_effective_versions')->where('policy_id', $policy->value)
                ->lockForUpdate()->first(['version_id', 'version_revision', 'generation']);
            if ($effective === null || DatabaseRow::integer($effective, 'generation') < 1) {
                throw new InvalidArgumentException('Effective notification policy version is unavailable.');
            }

            $version = DB::table('communication_notification_policy_versions')->where('id', DatabaseRow::string($effective, 'version_id'))
                ->where('policy_id', $policy->value)->lockForUpdate()
                ->first(['revision', 'state', 'configuration']);
            if ($version === null || DatabaseRow::integer($version, 'revision') !== DatabaseRow::integer($effective, 'version_revision')
                || DatabaseRow::string($version, 'state') !== NotificationPolicyVersionState::Published->value) {
                throw new InvalidArgumentException('Effective notification policy version is stale or unavailable.');
            }

            try {
                $configuration = NotificationPolicyConfiguration::fromArray($this->object(DatabaseRow::value($version, 'configuration')));
                $event = DB::table('communication_event_definitions')->where('id', $configuration->eventDefinition->value)
                    ->lockForUpdate()->first(['definition', 'revision', 'state']);
                if ($event === null || DatabaseRow::integer($event, 'revision') !== $configuration->eventDefinitionRevision
                    || DatabaseRow::string($event, 'state') !== NotificationEventDefinitionState::Active->value) {
                    throw new InvalidArgumentException('Notification policy event definition is stale or inactive.');
                }
                $eventDefinition = NotificationEventDefinitionContract::fromArray($this->object(DatabaseRow::value($event, 'definition')));
                $eventDefinition->validateRecipientCapability($configuration->recipientCapability, $configuration->purpose);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Notification policy runtime configuration is unavailable.', previous: $exception);
            }

            if ($configuration->eventDefinition->value !== DatabaseRow::string($logical, 'event_definition_id')
                || $configuration->eventDefinitionRevision !== DatabaseRow::integer($logical, 'event_definition_revision')
                || $configuration->purpose !== DatabaseRow::string($logical, 'purpose')
                || ! hash_equals($this->canonicalJson($configuration->applicability),
                    $this->canonicalJson($this->object(DatabaseRow::value($logical, 'applicability'))))
                || $configuration->governanceMode !== DatabaseRow::string($logical, 'governance_mode')
                || ! in_array($configuration->purpose, $eventDefinition->purposes, true)) {
                throw new InvalidArgumentException('Notification policy runtime binding is unavailable.');
            }

            return new NotificationPolicyRuntimeSelection(
                $policy,
                CanonicalIdentifier::fromString(DatabaseRow::string($effective, 'version_id')),
                $configuration,
                $eventDefinition,
                DatabaseRow::integer($logical, 'revision'),
                DatabaseRow::integer($version, 'revision'),
                DatabaseRow::integer($effective, 'generation'),
                $owner,
            );
        }, 3);
    }

    public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
    {
        $policyId = DB::table('communication_notification_policy_versions')->where('id', $version->value)
            ->value('policy_id');
        if (! is_string($policyId)) {
            throw new InvalidArgumentException('Effective notification policy version is unavailable.');
        }
        $selection = $this->currentForPolicy(CanonicalIdentifier::fromString($policyId));
        if ($selection->versionId->value !== $version->value) {
            throw new InvalidArgumentException('Notification policy version is no longer effective.');
        }

        return $selection;
    }

    /** @param array<string,mixed> $value */
    private function canonicalJson(array $value): string
    {
        $normalize = function (array $item) use (&$normalize): array {
            foreach ($item as $key => $child) {
                if (is_array($child)) {
                    $item[$key] = $normalize($child);
                }
            }
            if (! array_is_list($item)) {
                ksort($item, SORT_STRING);
            }

            return $item;
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private function object(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        }
        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Notification policy runtime record is unavailable.');
        }

        return $value;
    }
}
