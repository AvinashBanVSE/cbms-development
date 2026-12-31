<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationDeliveryRetryPolicy;
use App\Application\Communication\NotificationPolicyConfiguration;
use App\Application\Communication\NotificationPolicyState;
use App\Application\Communication\NotificationPolicyVersionState;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationPolicyConfigurationTest extends TestCase
{
    public function test_policy_configuration_keeps_registered_references_and_supports_unconditional_mode(): void
    {
        $configuration = new NotificationPolicyConfiguration(
            CanonicalIdentifier::generate(), 2, 'account.security', ['mode' => 'self'], 'independent',
            'designated_administrator', ['mode' => 'unconditional'], CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(), 'immediate');
        $stored = $configuration->toArray();
        $applicability = $stored['applicability'] ?? null;
        $condition = $stored['condition'] ?? null;
        if (! is_array($applicability) || ! is_array($condition)) {
            throw new InvalidArgumentException('Notification policy configuration shape is unavailable.');
        }

        self::assertSame('self', $applicability['mode'] ?? null);
        self::assertSame('unconditional', $condition['mode'] ?? null);
        self::assertSame(2, $stored['event_definition_revision']);
    }

    public function test_delivery_retry_limit_is_versioned_with_policy_and_legacy_defaults_remain_disabled(): void
    {
        $base = $this->configuration(['mode' => 'self']);
        $configured = NotificationPolicyConfiguration::fromArray([
            ...$base->toArray(), 'maximum_delivery_retries' => 2,
            'delivery_retry_interval_seconds' => 60, 'maximum_delivery_retry_age_seconds' => 3600,
        ]);
        self::assertSame(2, $configured->maximumDeliveryRetries);
        self::assertSame(60, $configured->deliveryRetryIntervalSeconds);
        self::assertSame(3600, $configured->maximumDeliveryRetryAgeSeconds);
        self::assertTrue($configured->deliveryRetryPolicy()->allowsRetryAfterAttempt(2));
        self::assertFalse($configured->deliveryRetryPolicy()->allowsRetryAfterAttempt(3));

        $legacy = $base->toArray();
        unset($legacy['maximum_delivery_retries']);
        $restoredLegacy = NotificationPolicyConfiguration::fromArray($legacy);
        self::assertSame(0, $restoredLegacy->maximumDeliveryRetries);
        self::assertFalse($restoredLegacy->deliveryRetryPolicy()->allowsRetryAfterAttempt(1));
    }

    public function test_enabled_retry_requires_explicit_positive_age_larger_than_fixed_interval(): void
    {
        $base = $this->configuration(['mode' => 'self'])->toArray();
        foreach ([
            [...$base, 'maximum_delivery_retries' => 1],
            [...$base, 'maximum_delivery_retries' => 1,
                'delivery_retry_interval_seconds' => 60, 'maximum_delivery_retry_age_seconds' => 60],
        ] as $invalid) {
            try {
                NotificationPolicyConfiguration::fromArray($invalid);
                self::fail('Enabled retries without a valid bounded schedule were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification policy configuration is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_fixed_retry_schedule_obeys_attempt_age_and_delivery_validity_bounds(): void
    {
        $createdAt = CarbonImmutable::parse('2026-01-01T00:00:00+00:00');
        $policy = new NotificationDeliveryRetryPolicy(2, 60, 900);

        $scheduled = $policy->nextRetryAt(1, $createdAt, $createdAt->addMinutes(10), null);
        self::assertSame('2026-01-01T00:11:00+00:00', $scheduled?->format(DATE_ATOM));
        self::assertNull($policy->nextRetryAt(3, $createdAt, $createdAt->addMinutes(10), null));
        self::assertNull($policy->nextRetryAt(1, $createdAt, $createdAt->addMinutes(14)->addSeconds(30), null));
        self::assertNull($policy->nextRetryAt(1, $createdAt, $createdAt,
            $createdAt->addSeconds(30)));
    }

    public function test_negative_delivery_retry_limit_is_rejected(): void
    {
        $configuration = $this->configuration(['mode' => 'self']);
        $this->expectExceptionMessage('Notification policy configuration is unavailable.');
        NotificationPolicyConfiguration::fromArray([
            ...$configuration->toArray(), 'maximum_delivery_retries' => -1,
        ]);
    }

    public function test_deserialization_rejects_integer_strings_that_overflow_php_integer_range(): void
    {
        $configuration = $this->configuration(['mode' => 'self']);
        $oversized = str_repeat('9', 100);
        foreach ([
            [...$configuration->toArray(), 'maximum_delivery_retries' => $oversized],
            [...$configuration->toArray(), 'event_definition_revision' => $oversized],
        ] as $stored) {
            try {
                NotificationPolicyConfiguration::fromArray($stored);
                self::fail('An out-of-range notification policy integer was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification policy configuration is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_conditional_policy_requires_a_nonempty_registered_expression(): void
    {
        try {
            new NotificationPolicyConfiguration(
                CanonicalIdentifier::generate(), 1, 'account.security', ['mode' => 'self'], 'independent',
                'designated_administrator', ['mode' => 'conditional'], CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(), 'immediate');
            self::fail('A conditional policy without an expression was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Conditional notification policy requires a registered expression.', $exception->getMessage());
        }
    }

    public function test_policy_configuration_deserialization_rejects_unregistered_fields(): void
    {
        $configuration = $this->configuration(['mode' => 'self']);

        $this->expectExceptionMessage('Notification policy configuration is unavailable.');

        NotificationPolicyConfiguration::fromArray([
            ...$configuration->toArray(),
            'unregistered_fallback' => true,
        ]);
    }

    public function test_unconditional_policy_cannot_carry_an_expression_or_secret_reference(): void
    {
        try {
            new NotificationPolicyConfiguration(
                CanonicalIdentifier::generate(), 1, 'account.security', ['mode' => 'self'], 'independent',
                'designated_administrator', ['mode' => 'unconditional', 'expression' => ['field' => 'active']],
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'immediate');
            self::fail('An unconditional policy carried a conditional expression.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unconditional notification policy cannot contain an expression.', $exception->getMessage());
        }

        try {
            new NotificationPolicyConfiguration(
                CanonicalIdentifier::generate(), 1, 'account.security', ['mode' => 'self', 'secret' => 'x'],
                'independent', 'designated_administrator', ['mode' => 'unconditional'], CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(), 'immediate');
            self::fail('A policy secret reference was accepted.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_selected_and_snapshot_applicability_require_unique_canonical_entities(): void
    {
        $selected = $this->configuration(['mode' => 'selected_entities', 'entity_ids' => [
            '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd001',
            '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd000',
        ]]);
        self::assertSame([
            'mode' => 'selected_entities',
            'entity_ids' => [
                '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd000',
                '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd001',
            ],
        ], $selected->applicability);

        $snapshot = $this->configuration(['mode' => 'current_snapshot', 'entity_ids' => [
            '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd002',
        ]]);
        self::assertSame('current_snapshot', $snapshot->applicability['mode']);
        self::assertSame(['018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd002'], $snapshot->applicability['entity_ids']);

        $this->expectException(InvalidArgumentException::class);
        $this->configuration(['mode' => 'selected_entities', 'entity_ids' => [
            '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd000',
            '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd000',
        ]]);
    }

    public function test_dynamic_applicability_requires_a_canonical_membership_reference(): void
    {
        $configuration = $this->configuration([
            'mode' => 'current_future_dynamic',
            'membership_reference' => '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd003',
        ]);
        self::assertSame('018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd003', $configuration->applicability['membership_reference']);

        $this->expectException(InvalidArgumentException::class);
        $this->configuration(['mode' => 'current_future_dynamic']);
    }

    public function test_self_applicability_cannot_smuggle_membership_or_unknown_fields(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->configuration(['mode' => 'self', 'entity_ids' => []]);
    }

    public function test_selected_and_snapshot_applicability_reject_missing_or_malformed_membership_lists(): void
    {
        foreach ([
            ['mode' => 'selected_entities'],
            ['mode' => 'current_snapshot'],
            ['mode' => 'selected_entities', 'entity_ids' => '018f4b1b-2f5a-7e45-9c6d-2c2a4a8fd000'],
            ['mode' => 'selected_entities', 'entity_ids' => []],
        ] as $applicability) {
            try {
                $this->configuration($applicability);
                self::fail('Malformed entity applicability was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Selected notification applicability requires entity identifiers.', $exception->getMessage());
            }
        }
    }

    public function test_policy_versions_only_publish_or_discard_from_draft(): void
    {
        self::assertTrue(NotificationPolicyVersionState::Draft->allowsTransitionTo(NotificationPolicyVersionState::Published));
        self::assertTrue(NotificationPolicyVersionState::Draft->allowsTransitionTo(NotificationPolicyVersionState::Discarded));
        self::assertFalse(NotificationPolicyVersionState::Published->allowsTransitionTo(NotificationPolicyVersionState::Draft));
        self::assertFalse(NotificationPolicyVersionState::Discarded->allowsTransitionTo(NotificationPolicyVersionState::Published));
    }

    public function test_logical_policy_lifecycle_requires_explicit_non_reversible_transitions(): void
    {
        self::assertTrue(NotificationPolicyState::Draft->allowsTransitionTo(NotificationPolicyState::Active));
        self::assertTrue(NotificationPolicyState::Draft->allowsTransitionTo(NotificationPolicyState::Archived));
        self::assertTrue(NotificationPolicyState::Active->allowsTransitionTo(NotificationPolicyState::Inactive));
        self::assertTrue(NotificationPolicyState::Inactive->allowsTransitionTo(NotificationPolicyState::Active));
        self::assertTrue(NotificationPolicyState::Active->allowsTransitionTo(NotificationPolicyState::Archived));
        self::assertFalse(NotificationPolicyState::Archived->allowsTransitionTo(NotificationPolicyState::Active));
    }

    public function test_draft_policy_versions_remain_editable_until_publication(): void
    {
        self::assertTrue(NotificationPolicyVersionState::Draft->allowsTransitionTo(NotificationPolicyVersionState::Published));
        self::assertFalse(NotificationPolicyVersionState::Published->allowsTransitionTo(NotificationPolicyVersionState::Published));
        self::assertFalse(NotificationPolicyVersionState::Discarded->allowsTransitionTo(NotificationPolicyVersionState::Published));
    }

    /** @param array<string,mixed> $applicability */
    private function configuration(array $applicability): NotificationPolicyConfiguration
    {
        return new NotificationPolicyConfiguration(
            CanonicalIdentifier::generate(), 1, 'account.security', $applicability, 'independent',
            'designated_administrator', ['mode' => 'unconditional'], CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(), 'immediate');
    }
}
