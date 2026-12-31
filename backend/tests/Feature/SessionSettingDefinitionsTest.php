<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\InitializationInventory;
use App\Shared\Configuration\TypedConfiguration;
use InvalidArgumentException;
use Tests\TestCase;

final class SessionSettingDefinitionsTest extends TestCase
{
    public function test_inventory_uses_source_approved_session_defaults(): void
    {
        $entries = array_column(array_filter(
            app(InitializationInventory::class)->settings('main'),
            static fn (array $entry): bool => is_string($entry['key'] ?? null)
                && str_starts_with($entry['key'], 'session.'),
        ), null, 'key');
        $this->assertSame([
            'session.web_limit' => 3,
            'session.desktop_limit' => 2,
            'session.mobile_limit' => 1,
            'session.overall_limit' => 6,
            'session.idle_minutes' => 30,
            'session.absolute_minutes' => 720,
            'session.access_token_minutes' => 15,
        ], array_column($entries, 'default', 'key'));
        $this->assertSame('Group 04 / SES.R013', $entries['session.web_limit']['source']);
        $this->assertSame('Group 04 / SES.R016', $entries['session.access_token_minutes']['source']);
        $this->assertSame('default', $entries['session.idle_minutes']['effectiveSource']);
    }

    public function test_fixed_platform_boundaries_are_available_in_each_inventory_and_cannot_be_overridden(): void
    {
        $inventory = app(InitializationInventory::class);
        foreach (['main', 'provider', 'organization', 'unit'] as $context) {
            $entries = array_filter($inventory->settings($context), static fn (array $entry): bool => $entry['initialCategory'] === 'fixed');
            $this->assertSame([
                'platform.country' => 'India',
                'platform.currency' => 'INR',
                'platform.currency_symbol' => '₹',
                'platform.time_zone' => 'Asia/Kolkata',
                'platform.ui_language' => 'English',
                'platform.communication_language' => 'English',
                'platform.system_calendar' => 'Gregorian',
                'platform.number_grouping' => 'Indian',
                'platform.measurement_system' => 'Metric',
            ], array_column($entries, 'effective', 'key'));
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid setting override.');
        app(TypedConfiguration::class)->resolve('platform.currency', 'main', local: ['value' => 'USD', 'version' => 1]);
    }

    public function test_source_approved_presentation_and_business_defaults_are_registered(): void
    {
        $entries = array_column(array_filter(
            app(InitializationInventory::class)->settings('main'),
            static fn (array $entry): bool => $entry['initialCategory'] === 'approved-default'
                && is_string($entry['key'] ?? null)
                && str_starts_with($entry['key'], 'platform.'),
        ), null, 'key');

        $this->assertSame([
            'platform.date_display_format' => 'DD/MM/YYYY',
            'platform.time_display_format' => '12-hour AM/PM',
            'platform.week_start_day' => 'Monday',
            'platform.general_working_week' => 'Monday-Saturday',
            'platform.general_weekly_holiday' => 'Sunday',
            'platform.financial_year' => 'April-March',
            'platform.amount_decimal_places' => 2,
            'platform.negative_amount_format' => 'minus-sign',
        ], array_column($entries, 'effective', 'key'));
        $this->assertSame('Master §6B.3(B)', $entries['platform.date_display_format']['source']);
        $this->assertSame('Master §6B.3(C)', $entries['platform.amount_decimal_places']['source']);
        $this->assertFalse($entries['platform.financial_year']['overridable']);
    }

    public function test_approved_display_settings_support_only_registered_inherited_overrides(): void
    {
        $configuration = app(TypedConfiguration::class);
        $inventory = array_column(app(InitializationInventory::class)->settings('main'), null, 'key');
        $date = $configuration->definition('platform.date_display_format');
        $time = $configuration->definition('platform.time_display_format');
        $weekStart = $configuration->definition('platform.week_start_day');

        self::assertSame(['DD/MM/YYYY', 'YYYY-MM-DD'], $inventory['platform.date_display_format']['allowedValues']);
        self::assertSame(['12-hour AM/PM', '24-hour'], $inventory['platform.time_display_format']['allowedValues']);
        self::assertSame(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            $inventory['platform.week_start_day']['allowedValues']);
        self::assertSame(['INR'], $inventory['platform.currency']['allowedValues']);
        self::assertSame(['main', 'provider', 'organization', 'unit'], $inventory['platform.currency']['contexts']);
        self::assertSame(['main', 'provider', 'organization', 'unit'], $inventory['platform.date_display_format']['contexts']);

        self::assertTrue($date->inheritable);
        self::assertTrue($date->overridable);
        self::assertSame(['DD/MM/YYYY', 'YYYY-MM-DD'], $date->allowedValues);
        self::assertTrue($time->inheritable);
        self::assertTrue($time->overridable);
        self::assertSame(['12-hour AM/PM', '24-hour'], $time->allowedValues);
        self::assertTrue($weekStart->inheritable);
        self::assertTrue($weekStart->overridable);
        self::assertContains('Sunday', $weekStart->allowedValues);

        $main = $configuration->resolve(
            'platform.date_display_format', 'main', local: ['value' => 'YYYY-MM-DD', 'version' => 2],
        );
        self::assertSame('YYYY-MM-DD', $main->value);
        self::assertSame('inherited', $configuration->resolve(
            'platform.date_display_format', 'provider', parent: $main,
        )->source);
        self::assertSame('Sunday', $configuration->resolve(
            'platform.week_start_day', 'organization', local: ['value' => 'Sunday', 'version' => 3],
        )->value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid setting override.');
        $configuration->resolve('platform.date_display_format', 'main', local: ['value' => 'arbitrary', 'version' => 4]);
    }

    public function test_fixed_platform_settings_expose_only_their_canonical_values(): void
    {
        $configuration = app(TypedConfiguration::class);

        foreach ([
            'platform.country' => 'India',
            'platform.currency' => 'INR',
            'platform.currency_symbol' => '₹',
            'platform.time_zone' => 'Asia/Kolkata',
            'platform.ui_language' => 'English',
            'platform.communication_language' => 'English',
            'platform.system_calendar' => 'Gregorian',
            'platform.number_grouping' => 'Indian',
            'platform.measurement_system' => 'Metric',
        ] as $key => $value) {
            $definition = $configuration->definition($key);
            self::assertSame([$value], $definition->allowedValues);
            self::assertSame($value, $definition->validate($value));
            try {
                $definition->validate($value.'-changed');
                self::fail('A non-canonical fixed platform value was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
