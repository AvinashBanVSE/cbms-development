<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalConditionOperator;
use App\Application\Approval\ApprovalConditionParameter;
use App\Application\Approval\ApprovalConditionType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ApprovalConditionParameterTest extends TestCase
{
    public function test_registration_requires_typed_operator_and_enum_value_lists(): void
    {
        foreach ([
            [ApprovalConditionType::STRING, ['equals'], []],
            [ApprovalConditionType::STRING, [ApprovalConditionOperator::EQUALS], ['hidden' => 'value']],
            [ApprovalConditionType::ENUM, [ApprovalConditionOperator::EQUALS], [17]],
            [ApprovalConditionType::ENUM, [ApprovalConditionOperator::EQUALS], ['one', 'one']],
        ] as [$type, $operators, $values]) {
            try {
                new ApprovalConditionParameter($type, $operators, $values);
                self::fail('Malformed registered approval condition metadata was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid registered approval condition parameter.', $exception->getMessage());
            }
        }
    }

    public function test_valid_registered_enum_parameter_is_preserved(): void
    {
        $parameter = new ApprovalConditionParameter(
            ApprovalConditionType::ENUM,
            [ApprovalConditionOperator::EQUALS],
            ['approved', 'denied'],
        );

        self::assertSame(['approved', 'denied'], $parameter->enumValues);
    }
}
