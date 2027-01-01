<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/**
 * Selects definitions by exact registered context and record type only.
 * Independent logical policies are retained; duplicate matches for one key conflict.
 * Group 13 13.04.R06, R14.
 */
final class RetentionPolicyApplicabilityResolver
{
    /**
     * @param  array<array-key, mixed>  $candidates
     */
    public static function resolve(string $contextReference, string $recordTypeId, array $candidates): RetentionPolicyResolution
    {
        if (! self::validReference($contextReference)
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $recordTypeId) !== 1
            || ! array_is_list($candidates)) {
            return RetentionPolicyResolution::indeterminate();
        }

        $matches = [];
        $definitionIds = [];
        foreach ($candidates as $candidate) {
            if (! $candidate instanceof RetentionPolicyDefinition) {
                return RetentionPolicyResolution::indeterminate();
            }
            if (isset($definitionIds[$candidate->definitionId->value])) {
                return RetentionPolicyResolution::conflict();
            }
            $definitionIds[$candidate->definitionId->value] = true;

            if ($candidate->contextReference === $contextReference
                && in_array($recordTypeId, $candidate->recordTypeIds, true)) {
                $key = $candidate->logicalKey();
                if (isset($matches[$key])) {
                    return RetentionPolicyResolution::conflict();
                }
                $matches[$key] = $candidate;
            }
        }

        if ($matches === []) {
            return RetentionPolicyResolution::noMatch();
        }

        ksort($matches, SORT_STRING);

        return RetentionPolicyResolution::resolved(array_values($matches));
    }

    private static function validReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
