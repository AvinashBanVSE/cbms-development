<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalCondition;
use App\Application\Approval\ApprovalConditionOperator;
use App\Application\Approval\ApprovalConditionType;
use App\Application\Approval\ApprovalPolicy;
use App\Application\Approval\ApprovalPolicySource;
use App\Application\Approval\ApprovalPolicyState;
use App\Application\Approval\ApprovalStage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ApprovalPolicyTest extends TestCase
{
    public function test_conditions_and_stages_must_be_lists_of_their_contract_types(): void
    {
        $condition = new ApprovalCondition('amount', ApprovalConditionType::INTEGER, ApprovalConditionOperator::EQUALS, 10);
        $stage = new ApprovalStage('review', 0, 1, []);
        foreach ([
            [['bad-condition'], []],
            [['named' => $condition], []],
            [[], ['bad-stage']],
            [[], ['named' => $stage]],
        ] as [$conditions, $stages]) {
            try {
                $this->policy($conditions, $stages);
                self::fail('Malformed approval policy collections were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid approval policy structure.', $exception->getMessage());
            }
        }
    }

    private function policy(array $conditions, array $stages): ApprovalPolicy
    {
        return new ApprovalPolicy(
            'policy-1', 'entity-1', 'account-1', 'business-1', ApprovalPolicySource::BUSINESS, null,
            'operation-1', [], $conditions, $stages, 1, ApprovalPolicyState::ACTIVE, 'creator-1',
        );
    }
}
