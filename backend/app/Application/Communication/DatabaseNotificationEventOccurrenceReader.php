<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Loads immutable occurrences against their exact historical definition revision. */
final class DatabaseNotificationEventOccurrenceReader implements NotificationEventOccurrenceReader
{
    public function forRegisteredConsumer(
        CanonicalIdentifier $occurrence,
        string $consumerReference,
    ): NotificationEventOccurrence {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $consumerReference) !== 1) {
            throw new InvalidArgumentException('Notification occurrence consumer is unavailable.');
        }
        $row = DB::table('communication_event_occurrences')->where('id', $occurrence->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Notification event occurrence is unavailable.');
        }
        $definitionId = CanonicalIdentifier::fromString(DatabaseRow::string($row, 'definition_id'));
        $revision = DatabaseRow::integer($row, 'definition_revision');
        $history = DB::table('communication_event_definition_history')
            ->where('event_definition_id', $definitionId->value)->where('revision', $revision)->first(['snapshot']);
        if ($history === null) {
            throw new InvalidArgumentException('Notification event definition history is unavailable.');
        }
        $snapshot = $this->decodeObject(DatabaseRow::string($history, 'snapshot'));
        $historicalDefinition = $snapshot['definition'] ?? null;
        if (($snapshot['id'] ?? null) !== $definitionId->value
            || ($snapshot['revision'] ?? null) !== $revision
            || ! is_array($historicalDefinition) || array_is_list($historicalDefinition)) {
            throw new InvalidArgumentException('Notification event definition history is unavailable.');
        }
        $definition = NotificationEventDefinitionContract::fromArray($historicalDefinition);
        $code = DatabaseRow::string($row, 'code');
        $source = DatabaseRow::string($row, 'source');
        $producer = DatabaseRow::string($row, 'producer');
        $purpose = DatabaseRow::string($row, 'purpose');
        $context = $this->decodeObject(DatabaseRow::string($row, 'context'));
        $payload = $this->decodeObject(DatabaseRow::string($row, 'payload'));
        if (($snapshot['code'] ?? null) !== $code || $definition->source !== $source
            || $definition->producer !== $producer || ! in_array($consumerReference, $definition->consumers, true)) {
            throw new InvalidArgumentException('Notification occurrence consumer is not registered.');
        }
        $definition->validateOccurrence($purpose, $context, $payload);
        $actorReference = DatabaseRow::string($row, 'actor_reference');

        return new NotificationEventOccurrence(
            $occurrence,
            $definitionId,
            $revision,
            $code,
            $source,
            $producer,
            $purpose,
            $definition,
            $context,
            $payload,
            CarbonImmutable::parse(DatabaseRow::string($row, 'occurred_at'))->utc(),
            DatabaseRow::string($row, 'outcome'),
            DatabaseRow::nullableString($row, 'related_record_reference'),
            $actorReference,
            DatabaseRow::nullableString($row, 'subject_reference'),
            DatabaseRow::nullableString($row, 'assignment_reference'),
            DatabaseRow::nullableInteger($row, 'assignment_version'),
            DatabaseRow::nullableString($row, 'workflow_reference'),
            DatabaseRow::nullableString($row, 'workflow_stage_reference'),
            DatabaseRow::nullableInteger($row, 'workflow_stage_version'),
        );
    }

    /** @return array<string,mixed> */
    private function decodeObject(string $json): array
    {
        try {
            $object = json_decode($json, flags: JSON_THROW_ON_ERROR);
            $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Notification event occurrence is corrupt.', previous: $exception);
        }
        if (! $object instanceof \stdClass || ! is_array($value)) {
            throw new InvalidArgumentException('Notification event occurrence is corrupt.');
        }

        return $value;
    }
}
