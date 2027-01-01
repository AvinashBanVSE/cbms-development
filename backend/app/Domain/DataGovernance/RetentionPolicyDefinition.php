<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Immutable provider-neutral retention definition metadata; it grants no disposal authority. */
final readonly class RetentionPolicyDefinition
{
    /**
     * @param  array<array-key, mixed>  $recordTypeIds
     * @param  array<array-key, mixed>  $legalBasisReferences
     * @param  array<array-key, mixed>  $versionReferences
     */
    public function __construct(
        public CanonicalIdentifier $definitionId,
        public string $namespace,
        public string $code,
        public string $purposeReference,
        public array $recordTypeIds,
        public string $contextReference,
        public string $authorityReference,
        public RetentionAnchor $anchor,
        public ?string $approvedAnchorContractReference,
        public RetentionMode $mode,
        public ?RetentionPeriod $minimumPreservation,
        public ?RetentionPeriod $maximumRetention,
        public ?RetentionPeriod $operationalAvailability,
        public ?RetentionPeriod $exportAvailability,
        public ?RetentionPeriod $reviewInterval,
        public ?string $exceptionalIndefiniteJustificationReference,
        public array $legalBasisReferences,
        public string $permittedPostRetentionActionReference,
        public array $versionReferences,
    ) {
        if (! self::validName($namespace) || ! self::validName($code)
            || ! self::validReference($purposeReference)
            || ! self::validReference($contextReference)
            || ! self::validReference($authorityReference)
            || ! self::validReference($permittedPostRetentionActionReference)
            || ! self::validRecordTypeList($recordTypeIds)
            || $recordTypeIds === []
            || ! self::validReferenceList($legalBasisReferences)
            || $legalBasisReferences === []
            || ! self::validReferenceList($versionReferences)
            || $versionReferences === []
            || ($anchor === RetentionAnchor::OtherApprovedEvent
                ? ! is_string($approvedAnchorContractReference)
                    || ! self::validReference($approvedAnchorContractReference)
                : $approvedAnchorContractReference !== null)
            || ($mode === RetentionMode::Finite && $minimumPreservation === null && $maximumRetention === null)
            || ($mode === RetentionMode::ExceptionalIndefinite
                ? ! is_string($exceptionalIndefiniteJustificationReference)
                    || ! self::validReference($exceptionalIndefiniteJustificationReference)
                    || $reviewInterval === null
                : $exceptionalIndefiniteJustificationReference !== null)) {
            throw new InvalidArgumentException('Retention policy definition metadata is unavailable.');
        }
    }

    /** Stable key for the repository uniqueness constraint; no persistence is performed here. */
    public function logicalKey(): string
    {
        return $this->namespace.':'.$this->code;
    }

    public function fingerprint(): string
    {
        $period = static fn (?RetentionPeriod $value): ?array => $value === null
            ? null
            : [$value->amount, $value->unit->value];

        return hash('sha256', json_encode([
            $this->definitionId->value,
            $this->logicalKey(),
            $this->purposeReference,
            $this->recordTypeIds,
            $this->contextReference,
            $this->authorityReference,
            $this->anchor->value,
            $this->approvedAnchorContractReference,
            $this->mode->value,
            $period($this->minimumPreservation),
            $period($this->maximumRetention),
            $period($this->operationalAvailability),
            $period($this->exportAvailability),
            $period($this->reviewInterval),
            $this->exceptionalIndefiniteJustificationReference,
            $this->legalBasisReferences,
            $this->permittedPostRetentionActionReference,
            $this->versionReferences,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function validName(string $value): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $value) === 1;
    }

    private static function validReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }

    /** @param array<array-key, mixed> $recordTypeIds */
    private static function validRecordTypeList(array $recordTypeIds): bool
    {
        if (! array_is_list($recordTypeIds)) {
            return false;
        }

        $seen = [];
        foreach ($recordTypeIds as $recordTypeId) {
            if (! is_string($recordTypeId)
                || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $recordTypeId) !== 1
                || isset($seen[$recordTypeId])) {
                return false;
            }
            $seen[$recordTypeId] = true;
        }

        return true;
    }

    /** @param array<array-key, mixed> $references */
    private static function validReferenceList(array $references): bool
    {
        if (! array_is_list($references)) {
            return false;
        }

        $seen = [];
        foreach ($references as $reference) {
            if (! is_string($reference) || ! self::validReference($reference) || isset($seen[$reference])) {
                return false;
            }
            $seen[$reference] = true;
        }

        return true;
    }
}
