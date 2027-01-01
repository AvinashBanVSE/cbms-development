<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/** Immutable deterministic set of applicable logical definitions, not policy versions. */
final readonly class RetentionPolicyResolution
{
    /** @param list<RetentionPolicyDefinition> $definitions */
    private function __construct(
        public RetentionPolicyResolutionOutcome $outcome,
        public array $definitions,
    ) {}

    public static function noMatch(): self
    {
        return new self(RetentionPolicyResolutionOutcome::NoMatch, []);
    }

    public static function conflict(): self
    {
        return new self(RetentionPolicyResolutionOutcome::PolicyConflict, []);
    }

    public static function indeterminate(): self
    {
        return new self(RetentionPolicyResolutionOutcome::Indeterminate, []);
    }

    /** @param array<array-key, mixed> $definitions */
    public static function resolved(array $definitions): self
    {
        if ($definitions === [] || ! array_is_list($definitions)) {
            throw new InvalidArgumentException('Retention policy resolution is unavailable.');
        }

        $verified = [];
        $definitionIds = [];
        foreach ($definitions as $definition) {
            if (! $definition instanceof RetentionPolicyDefinition) {
                throw new InvalidArgumentException('Retention policy resolution is unavailable.');
            }
            if (isset($definitionIds[$definition->definitionId->value])) {
                return self::conflict();
            }
            $definitionIds[$definition->definitionId->value] = true;

            $key = $definition->logicalKey();
            if (isset($verified[$key])) {
                return self::conflict();
            }
            $verified[$key] = $definition;
        }
        ksort($verified, SORT_STRING);

        return new self(RetentionPolicyResolutionOutcome::Resolved, array_values($verified));
    }

    public function fingerprint(): string
    {
        if ($this->outcome !== RetentionPolicyResolutionOutcome::Resolved) {
            throw new InvalidArgumentException('Retention policy resolution is unavailable.');
        }

        return hash('sha256', json_encode(
            array_map(static fn (RetentionPolicyDefinition $definition): string => $definition->fingerprint(), $this->definitions),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
    }
}
