<?php

declare(strict_types=1);

namespace Tests\Feature\Commercial;

use App\Application\Commercial\CommercialEntitlementComposition as Rule;
use App\Application\Commercial\CommercialEntitlementDefinition;
use App\Application\Commercial\CommercialEntitlementEligibility;
use App\Application\Commercial\CommercialEntitlementEligibilityState as State;
use App\Application\Commercial\CommercialEntitlementLimit as Limit;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialEntitlementCompositionTest extends TestCase
{
    private function eligible(string $type, Rule $rule, State $state = State::Effective,
        array $controlledValues = []): CommercialEntitlementEligibility
    {
        return new CommercialEntitlementEligibility('feature.test', $state,
            new CommercialEntitlementDefinition($type, 'unit', 'customer', $rule, controlledValues: $controlledValues),
            CanonicalIdentifier::generate(), [], 'isolated composition fixture');
    }

    public function test_values_compose_exactly_and_boolean_duplicates_do_not_stack(): void
    {
        self::assertSame('0.3', $this->eligible('decimal', Rule::Additive)->compose(['base' => '0.1', 'addon' => '0.2']));
        self::assertSame(8, $this->eligible('integer', Rule::Maximum)->compose(['base' => 8, 'addon' => 3]));
        self::assertTrue($this->eligible('boolean', Rule::Boolean)->compose(['base' => true, 'addon' => true]));
        self::assertSame('basic', $this->eligible('string', Rule::Exclusive,
            controlledValues: ['basic'])->compose(['base' => 'basic'], ['basic']));
        self::assertSame(0, $this->eligible('integer', Rule::Replacement)
            ->compose(['override' => 0, 'base' => 5], [], 'override'));
    }

    public function test_zero_missing_unlimited_and_restricted_are_distinct(): void
    {
        $eligibility = $this->eligible('integer', Rule::Additive);
        self::assertSame(0, $eligibility->compose(['base' => 0]));
        self::assertSame(Limit::Missing, $eligibility->compose([]));
        self::assertSame(Limit::Unlimited, $eligibility->compose(['base' => 1, 'addon' => Limit::Unlimited]));
        self::assertSame(Limit::Restricted, $this->eligible('integer', Rule::Maximum, State::Restricted)
            ->compose(['base' => Limit::Unlimited]));
        self::assertSame(Limit::NotApplicable, $this->eligible('integer', Rule::Maximum, State::NotApplicable)
            ->compose(['base' => 0]));
    }

    public function test_malformed_or_conflicting_contributions_never_grant(): void
    {
        foreach ([
            ['integer', Rule::Additive, ['base' => PHP_INT_MAX, 'addon' => 1]],
            ['integer', Rule::Maximum, ['base' => Limit::Unlimited, 'addon' => -1]],
            ['decimal', Rule::Additive, ['base' => 0.1]],
            ['string', Rule::Exclusive, ['base' => 'unknown']],
            ['boolean', Rule::Exclusive, ['base' => true, 'addon' => false]],
            ['integer', Rule::Replacement, ['override' => 1]],
            ['boolean', Rule::Boolean, ['base' => 1]],
        ] as [$type, $rule, $values]) {
            try {
                $this->eligible($type, $rule)->compose($values);
                self::fail('Invalid entitlement accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('entitlement', $error->getMessage());
            }
        }
    }

    public function test_caller_cannot_expand_the_published_controlled_string_values(): void
    {
        $eligibility = $this->eligible('string', Rule::Exclusive, controlledValues: ['basic']);

        try {
            $eligibility->compose(['base' => 'unpublished'], ['unpublished']);
            self::fail('Caller-supplied values expanded the published controlled String catalogue.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial entitlement controlled values are unavailable.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $eligibility->compose(['base' => 'unpublished']);
    }

    public function test_catalogue_definition_rejects_composition_rules_incompatible_with_value_type(): void
    {
        foreach ([
            ['boolean', Rule::Additive],
            ['string', Rule::Maximum],
            ['integer', Rule::Boolean],
            ['decimal', Rule::Boolean],
        ] as [$type, $rule]) {
            try {
                new CommercialEntitlementDefinition($type, 'unit', 'customer', $rule);
                self::fail('Incompatible entitlement composition was accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertSame(
                    'Commercial entitlement composition is unsupported for its value type.',
                    $error->getMessage(),
                );
            }
        }
    }

    public function test_versioned_configured_values_preserve_zero_unlimited_and_controlled_strings(): void
    {
        $zero = CommercialEntitlementDefinition::fromArray([
            'value_type' => 'integer', 'unit' => 'seat', 'context' => 'customer',
            'composition' => Rule::Maximum->value,
            'configured_value' => ['state' => 'finite', 'value' => 0],
        ]);
        self::assertSame(0, $zero->configuredValue);
        self::assertSame($zero->toArray(), CommercialEntitlementDefinition::fromArray($zero->toArray())->toArray());

        $unlimited = CommercialEntitlementDefinition::fromArray([
            'value_type' => 'integer', 'unit' => 'seat', 'context' => 'customer',
            'composition' => Rule::Maximum->value,
            'configured_value' => ['state' => 'unlimited'],
        ]);
        self::assertSame(Limit::Unlimited, $unlimited->configuredValue);

        $controlled = CommercialEntitlementDefinition::fromArray([
            'value_type' => 'string', 'unit' => 'tier', 'context' => 'customer',
            'composition' => Rule::Exclusive->value,
            'controlled_values' => ['basic', 'pro'],
            'configured_value' => ['state' => 'finite', 'value' => 'pro'],
        ]);
        self::assertSame('pro', $controlled->configuredValue);
        $this->expectException(InvalidArgumentException::class);
        CommercialEntitlementDefinition::fromArray([
            'value_type' => 'string', 'unit' => 'tier', 'context' => 'customer',
            'composition' => Rule::Exclusive->value,
            'controlled_values' => ['basic', 'pro'],
            'configured_value' => ['state' => 'finite', 'value' => 'unlisted'],
        ]);
    }

    public function test_eligible_entitlement_without_a_configured_value_remains_missing(): void
    {
        self::assertSame(Limit::Missing, $this->eligible('integer', Rule::Maximum)->configuredValue());
    }
}
