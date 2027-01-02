<?php

declare(strict_types=1);

namespace App\Application\Approval;

use InvalidArgumentException;

/** Server-owned semantic definition for one condition parameter of a registered operation. */
final readonly class ApprovalConditionParameter
{
    /** @param list<ApprovalConditionOperator> $operators
     * @param  list<string>  $enumValues
     */
    public function __construct(
        public ApprovalConditionType $type,
        public array $operators,
        public array $enumValues = [],
    ) {
        if (! self::validOperators($operators) || ! self::validEnumValues($enumValues)) {
            throw new InvalidArgumentException('Invalid registered approval condition parameter.');
        }
        foreach ($operators as $operator) {
            if (in_array($operator, [ApprovalConditionOperator::GREATER_THAN, ApprovalConditionOperator::GREATER_THAN_OR_EQUAL,
                ApprovalConditionOperator::LESS_THAN, ApprovalConditionOperator::LESS_THAN_OR_EQUAL], true)
                && ! in_array($type, [ApprovalConditionType::INTEGER, ApprovalConditionType::DATE], true)) {
                throw new InvalidArgumentException('Invalid registered approval condition parameter.');
            }
        }
        if (($type === ApprovalConditionType::ENUM) !== ($enumValues !== [])
            || count(array_unique($enumValues)) !== count($enumValues)) {
            throw new InvalidArgumentException('Invalid registered approval condition parameter.');
        }
        foreach ($enumValues as $value) {
            if ($value === '') {
                throw new InvalidArgumentException('Invalid registered approval condition parameter.');
            }
        }
    }

    /** Keep runtime validation independent from the PHPDoc promises made by internal callers. */
    private static function validOperators(mixed $operators): bool
    {
        return is_array($operators) && array_is_list($operators) && $operators !== []
            && array_filter($operators, static fn (mixed $operator): bool => ! $operator instanceof ApprovalConditionOperator) === []
            && count(array_unique($operators, SORT_REGULAR)) === count($operators);
    }

    private static function validEnumValues(mixed $enumValues): bool
    {
        return is_array($enumValues) && array_is_list($enumValues)
            && array_filter($enumValues, static fn (mixed $value): bool => ! is_string($value)) === [];
    }
}
