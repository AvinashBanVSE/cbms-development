<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Trusted event/policy facts passed from the notification owner to a registered selector. */
final readonly class NotificationRecipientSelectionRequest
{
    /** @param array<string,mixed> $context @param array<string,mixed> $payload */
    public function __construct(
        public NotificationEventDefinitionContract $event,
        public NotificationRecipientCapabilityContract $capability,
        public string $purpose,
        public array $context,
        public array $payload,
        public ?string $actorReference = null,
        public ?string $subjectReference = null,
        public ?string $recordReference = null,
        public ?string $assignmentReference = null,
        public ?int $assignmentVersion = null,
        public ?string $workflowReference = null,
        public ?string $workflowStageReference = null,
        public ?int $workflowStageVersion = null,
        public ?CarbonImmutable $occurredAt = null,
        public ?string $consumerReference = null,
    ) {
        $registeredCapability = $this->event->recipientCapabilityInventory[$this->capability->code] ?? null;
        if ($registeredCapability === null || $registeredCapability !== $this->capability->toArray()) {
            throw new InvalidArgumentException('Notification recipient selection capability is unavailable.');
        }
        $this->event->validateRecipientCapability($this->capability->code, $this->purpose);
        $this->event->validateOccurrence($this->purpose, $this->context, $this->payload);
        if ($this->capability->purpose !== $this->purpose
            || ($this->context['type'] ?? null) !== $this->capability->context) {
            throw new InvalidArgumentException('Notification recipient selection context is unavailable.');
        }
        if ($consumerReference !== null && (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $consumerReference) !== 1
            || ! in_array($consumerReference, $this->event->consumers, true))) {
            throw new InvalidArgumentException('Notification recipient selection consumer is unavailable.');
        }
        foreach ([$actorReference, $subjectReference, $recordReference, $assignmentReference,
            $workflowReference, $workflowStageReference] as $reference) {
            if ($reference !== null && ($reference === '' || trim($reference) !== $reference
                || mb_strlen($reference) > 150 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1)) {
                throw new InvalidArgumentException('Notification occurrence identity is unavailable.');
            }
        }
        if (($assignmentReference === null) !== ($assignmentVersion === null)
            || ($assignmentVersion !== null && $assignmentVersion < 1)) {
            throw new InvalidArgumentException('Notification assignment version is unavailable.');
        }
        if (($workflowReference === null) !== ($workflowStageReference === null)
            || ($workflowReference === null) !== ($workflowStageVersion === null)
            || ($workflowStageVersion !== null && $workflowStageVersion < 1)) {
            throw new InvalidArgumentException('Notification workflow stage version is unavailable.');
        }
    }
}
