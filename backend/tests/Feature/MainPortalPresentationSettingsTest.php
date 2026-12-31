<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Configuration\DatabaseMainPortalPresentationSettingReader;
use App\Application\Configuration\MainPortalPresentationSettings;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class MainPortalPresentationSettingsTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<array{operation:string,actor:?string,before:array<string,mixed>,after:array<string,mixed>,reason:string}> */
    private array $verified = [];

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertSame('configuration.update', $operation);
        $this->verified[] = [
            'operation' => $operation, 'actor' => $actor?->value,
            'before' => $before, 'after' => $after, 'reason' => $reason,
        ];
    }

    public function test_main_portal_presentation_defaults_are_read_versioned_and_replay_safe(): void
    {
        $portal = $this->installedPortal();
        $actor = CanonicalIdentifier::generate();
        $request = CanonicalIdentifier::generate();
        $settings = new MainPortalPresentationSettings(
            app(\App\Shared\Configuration\TypedConfiguration::class),
            $this,
            new ExecutionTransaction(new EventRegistry),
        );

        $initial = $settings->read($portal);
        self::assertSame('DD/MM/YYYY', $initial['platform.date_display_format']->value);
        self::assertSame('default', $initial['platform.date_display_format']->source);
        self::assertSame(1, $initial['platform.date_display_format']->valueVersion);

        self::assertSame(1, $settings->set(
            $portal, 'platform.date_display_format', 'YYYY-MM-DD', 0, $actor, $request,
            'set Main Portal date display format',
        ));
        $effective = $settings->read($portal);
        self::assertSame('YYYY-MM-DD', $effective['platform.date_display_format']->value);
        self::assertSame('override', $effective['platform.date_display_format']->source);
        self::assertSame(1, $effective['platform.date_display_format']->valueVersion);
        self::assertSame('12-hour AM/PM', $effective['platform.time_display_format']->value);

        self::assertSame(1, $settings->set(
            $portal, 'platform.date_display_format', 'YYYY-MM-DD', 0, $actor, $request,
            'set Main Portal date display format',
        ));
        self::assertSame(1, DB::table('main_portal_presentation_setting_revisions')
            ->where('portal_id', $portal->value)->where('setting_key', 'platform.date_display_format')->count());
        self::assertCount(2, $this->verified);
    }

    public function test_presentation_defaults_inherit_into_provider_organization_and_unit_contexts(): void
    {
        $portal = $this->installedPortal();
        $actor = CanonicalIdentifier::generate();
        $settings = new MainPortalPresentationSettings(
            app(\App\Shared\Configuration\TypedConfiguration::class),
            $this,
            new ExecutionTransaction(new EventRegistry),
        );
        $settings->set($portal, 'platform.date_display_format', 'YYYY-MM-DD', 0,
            $actor, CanonicalIdentifier::generate(), 'set inherited Main Portal display default');
        $reader = new DatabaseMainPortalPresentationSettingReader(
            app(\App\Shared\Configuration\TypedConfiguration::class),
        );

        foreach (['provider', 'organization', 'unit'] as $context) {
            $inherited = $reader->inherited($context);
            self::assertSame($portal->value, $inherited['scope']->value);
            self::assertSame('YYYY-MM-DD', $inherited['settings']['platform.date_display_format']->value);
            self::assertSame('inherited', $inherited['settings']['platform.date_display_format']->source);
            self::assertSame(1, $inherited['settings']['platform.date_display_format']->valueVersion);
            self::assertSame(1, $inherited['revisions']['platform.date_display_format'][$portal->value]);
        }
    }

    public function test_main_portal_presentation_setting_rejects_invalid_and_stale_changes(): void
    {
        $portal = $this->installedPortal();
        $actor = CanonicalIdentifier::generate();
        $settings = new MainPortalPresentationSettings(
            app(\App\Shared\Configuration\TypedConfiguration::class),
            $this,
            new ExecutionTransaction(new EventRegistry),
        );

        try {
            $settings->set($portal, 'platform.date_display_format', 'MM/DD/YYYY', 0,
                $actor, CanonicalIdentifier::generate(), 'reject unsupported date format');
            self::fail('An unsupported presentation value was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid setting value.', $exception->getMessage());
        }

        $settings->set($portal, 'platform.week_start_day', 'Sunday', 0,
            $actor, CanonicalIdentifier::generate(), 'set Main Portal week start');
        try {
            $settings->set($portal, 'platform.week_start_day', 'Monday', 0,
                $actor, CanonicalIdentifier::generate(), 'reject stale Main Portal week start');
            self::fail('A stale presentation revision was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Main Portal presentation setting is stale.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('main_portal_presentation_setting_revisions')
            ->where('portal_id', $portal->value)->where('setting_key', 'platform.week_start_day')->count());
    }

    private function installedPortal(): CanonicalIdentifier
    {
        $portal = CanonicalIdentifier::generate();
        $target = CanonicalIdentifier::generate();
        $ownership = CanonicalIdentifier::generate();
        $owner = CanonicalIdentifier::generate();
        $now = now('UTC');
        DB::table('installation_controls')->insert([
            'target_id' => $target->value, 'state' => 'installed', 'generation' => 1,
            'operator_reference' => 'fixture:MainPortalPresentationSettingsTest', 'blocked_until' => null,
            'installed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('owner_masters')->insert([
            'id' => $owner->value, 'owner_type' => 'individual', 'official_name' => 'Synthetic Test Owner',
            'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('ownership_sets')->insert([
            'id' => $ownership->value, 'business_type' => 'main', 'business_id' => $portal->value,
            'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('ownership_links')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'set_id' => $ownership->value,
            'owner_id' => $owner->value, 'created_at' => $now,
        ]);
        DB::table('main_portal_identity')->insert([
            'slot' => 1, 'id' => $portal->value, 'target_id' => $target->value,
            'ownership_set_id' => $ownership->value, 'legal_name' => 'Synthetic CBMS Test Portal',
            'legal_form' => 'test_fixture', 'created_at' => $now,
        ]);

        return $portal;
    }
}
