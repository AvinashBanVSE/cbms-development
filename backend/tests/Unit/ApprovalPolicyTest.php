<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalCondition;
use App\Application\Approval\ApprovalConditionOperator;
use App\Application\Approval\ApprovalConditionType;
use App\Application\Approval\ApprovalPolicy;
use App\Application\Approval\ApprovalPolicySource;
use App\Application\Approval\ApprovalPolicyState;
use App\Application\Approval\ApprovalPolicyResolver;
use App\Application\Approval\ApprovalResolutionContext;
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

    public function test_persisted_policy_references_must_fit_schema_and_reject_control_bytes(): void
    {
        foreach ([
            ['governingEntity' => str_repeat('x', 151)],
            ['accountContext' => "account\nspoofed"],
            ['businessContext' => "business\xFF"],
            ['creatorReference' => '   '],
            ['target' => str_repeat('x', 151)],
        ] as $override) {
            try {
                $this->policy([], [], $override);
                self::fail('Invalid persisted approval policy reference was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $policy = $this->policy([], [], ['governingEntity' => 'Société Exemple']);
        self::assertSame('Société Exemple', $policy->governingEntity);
    }

    public function test_policy_matching_uses_business_context_as_the_governing_entity_fallback(): void
    {
        $context = ApprovalResolutionContext::fromVerifiedFacts(
            'actor-1', 'account-1', 'business-1', 'operation-1', 'target-1',
        );
        $policy = $this->policy([], [], ['governingEntity' => 'unrelated-entity']);

        $resolution = (new ApprovalPolicyResolver)->resolve($context, [$policy]);

        self::assertFalse($resolution->configured);
    }

    private function policy(array $conditions, array $stages, array $override = []): ApprovalPolicy
    {
        return new ApprovalPolicy(
            'policy-1', $override['governingEntity'] ?? 'business-1', $override['accountContext'] ?? 'account-1',
            $override['businessContext'] ?? 'business-1', ApprovalPolicySource::BUSINESS, null,
            'operation-1', isset($override['target']) ? ['target' => $override['target']] : [],
            $conditions, $stages, 1, ApprovalPolicyState::ACTIVE, $override['creatorReference'] ?? 'creator-1',
        );
    }
}
