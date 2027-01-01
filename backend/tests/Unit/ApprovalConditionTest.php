<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalCondition;
use App\Application\Approval\ApprovalConditionOperator;
use App\Application\Approval\ApprovalConditionType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ApprovalConditionTest extends TestCase
{
    public function test_condition_key_fits_persistence_limit_and_rejects_unsafe_bytes(): void
    {
        foreach ([str_repeat('k', 151), "condition\nspoofed", "condition\xFF", '   '] as $key) {
            try {
                new ApprovalCondition($key, ApprovalConditionType::STRING, ApprovalConditionOperator::EQUALS, 'safe');
                self::fail('Invalid approval condition key was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid approval condition.', $exception->getMessage());
            }
        }

        $condition = new ApprovalCondition('état', ApprovalConditionType::STRING, ApprovalConditionOperator::EQUALS, 'valid');
        self::assertSame('état', $condition->key);
    }
}
