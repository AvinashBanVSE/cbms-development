<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Authorization\EffectiveGrant;
use App\Application\Authorization\RoleOwner;
use App\Application\Configuration\AuthorizedBusinessPresentationSettingsOperations;
use App\Application\Configuration\BusinessPresentationSettings;
use App\Application\Configuration\BusinessPresentationSettingsGateway;
use App\Application\Configuration\BusinessAccountPresentationSettingsGateway;
use App\Application\Configuration\DatabaseMainPortalPresentationSettingReader;
use App\Application\Configuration\MainPortalPresentationSettings;
use App\Application\Configuration\MainPortalBusinessPresentationSettingsGateway;
use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Execution\TrustedContext;
use App\Application\Security\MainPortalInstallationAccess;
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

    private bool $denyChanges = false;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertSame('configuration.update', $operation);
        if ($this->denyChanges) {
            throw new InvalidArgumentException('Synthetic configuration permission denied.');
        }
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

        foreach (["invalid\x01reason", "invalid\x7Freason"] as $reason) {
            try {
                $settings->set($portal, 'platform.date_display_format', 'YYYY-MM-DD', 0,
                    CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $reason);
                self::fail('A control character was accepted in a Main Portal setting reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Main Portal presentation setting change is unavailable.', $exception->getMessage());
            }
        }
        self::assertSame(0, DB::table('main_portal_presentation_setting_revisions')
            ->where('portal_id', $portal->value)->where('setting_key', 'platform.date_display_format')->count());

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
        try {
            $settings->set($portal, 'platform.date_display_format', 'YYYY-MM-DD', 0, $actor, $request,
                'replay with a different audit reason');
            self::fail('A presentation request key was rebound to a different audit reason.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Attempt conflict or uncertain outcome.', $exception->getMessage());
        }
        self::assertCount(3, $this->verified);
    }

    public function test_provider_and_organization_unit_overrides_follow_separate_governance_paths(): void
    {
        $portal = $this->installedPortal();
        $typed = app(\App\Shared\Configuration\TypedConfiguration::class);
        $execution = new ExecutionTransaction(new EventRegistry);
        $main = new MainPortalPresentationSettings($typed, $this, $execution);
        $main->set($portal, 'platform.date_display_format', 'DD/MM/YYYY', 0,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'set Main Portal date default');

        $provider = $this->activeBusiness('provider');
        $organization = $this->activeBusiness('organization');
        $unrelatedOrganization = $this->activeBusiness('organization');
        $distributor = $this->activeBusiness('distributor', $organization);
        $shop = $this->activeBusiness('shop', $organization);
        $writer = new BusinessPresentationSettings($typed, $this, $execution);
        $verifiedBeforeInvalidReasons = count($this->verified);
        foreach (["invalid\x01reason", "invalid\x7Freason"] as $reason) {
            try {
                $writer->set($organization, 'platform.date_display_format', 'DD/MM/YYYY', 0,
                    CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $reason);
                self::fail('A control character was accepted in a business presentation setting reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Business presentation setting change is unavailable.', $exception->getMessage());
            }
        }
        self::assertCount($verifiedBeforeInvalidReasons, $this->verified);
        self::assertSame(0, DB::table('business_presentation_setting_revisions')
            ->where('scope_id', $organization->id->value)->where('setting_key', 'platform.date_display_format')->count());
        $providerActor = CanonicalIdentifier::generate();
        $providerRequest = CanonicalIdentifier::generate();
        $writer->set($provider, 'platform.date_display_format', 'YYYY-MM-DD', 0,
            $providerActor, $providerRequest, 'set provider date preference');
        self::assertSame('main', $this->verified[1]['after']['parent_scope_kind']);
        self::assertSame($portal->value, $this->verified[1]['after']['parent_scope_id']);
        self::assertSame(1, $writer->set($provider, 'platform.date_display_format', 'YYYY-MM-DD', 0,
            $providerActor, $providerRequest, 'set provider date preference'));
        self::assertSame(1, DB::table('business_presentation_setting_revisions')
            ->where('scope_id', $provider->id->value)->where('setting_key', 'platform.date_display_format')->count());
        try {
            $writer->set($provider, 'platform.date_display_format', 'YYYY-MM-DD', 0,
                $providerActor, $providerRequest, 'replay with a different audit reason');
            self::fail('A business presentation request key was rebound to a different audit reason.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Attempt conflict or uncertain outcome.', $exception->getMessage());
        }
        $organizationChange = count($this->verified);
        $writer->set($organization, 'platform.date_display_format', 'DD/MM/YYYY', 0,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'set organization date default');
        self::assertSame('main', $this->verified[$organizationChange]['after']['parent_scope_kind']);
        self::assertSame($portal->value, $this->verified[$organizationChange]['after']['parent_scope_id']);
        $unitChange = count($this->verified);

        $reader = new DatabaseMainPortalPresentationSettingReader($typed);
        $providerEffective = $reader->forOwner($provider);
        $organizationEffective = $reader->forOwner($organization);
        $shopInherited = $reader->forOwner($shop);
        self::assertSame('YYYY-MM-DD', $providerEffective['settings']['platform.date_display_format']->value);
        self::assertSame($provider->id->value, $providerEffective['sources']['platform.date_display_format']);
        self::assertSame('DD/MM/YYYY', $organizationEffective['settings']['platform.date_display_format']->value);
        self::assertSame($organization->id->value, $organizationEffective['sources']['platform.date_display_format']);
        self::assertSame('DD/MM/YYYY', $shopInherited['settings']['platform.date_display_format']->value);
        self::assertSame($organization->id->value, $shopInherited['sources']['platform.date_display_format']);
        self::assertSame(1, $shopInherited['revisions']['platform.date_display_format'][$organization->id->value]);
        $unrelated = $reader->forOwner($unrelatedOrganization);
        self::assertSame('DD/MM/YYYY', $unrelated['settings']['platform.date_display_format']->value);
        self::assertSame('inherited', $unrelated['settings']['platform.date_display_format']->source);
        self::assertSame($portal->value, $unrelated['sources']['platform.date_display_format']);

        $writer->set($shop, 'platform.date_display_format', 'YYYY-MM-DD', 0,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'set shop date override');
        self::assertSame('organization', $this->verified[$unitChange]['after']['parent_scope_kind']);
        self::assertSame($organization->id->value, $this->verified[$unitChange]['after']['parent_scope_id']);
        $shopEffective = $reader->forOwner($shop);
        self::assertSame('YYYY-MM-DD', $shopEffective['settings']['platform.date_display_format']->value);
        self::assertSame($shop->id->value, $shopEffective['sources']['platform.date_display_format']);
        self::assertSame(1, $shopEffective['revisions']['platform.date_display_format'][$organization->id->value]);
        self::assertSame(1, $shopEffective['revisions']['platform.date_display_format'][$shop->id->value]);

        $distributorChange = count($this->verified);
        $writer->set($distributor, 'platform.date_display_format', 'DD/MM/YYYY', 0,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'set distributor date override');
        self::assertSame('organization', $this->verified[$distributorChange]['after']['parent_scope_kind']);
        self::assertSame($organization->id->value, $this->verified[$distributorChange]['after']['parent_scope_id']);
        $distributorEffective = $reader->forOwner($distributor);
        self::assertSame('DD/MM/YYYY', $distributorEffective['settings']['platform.date_display_format']->value);
        self::assertSame($distributor->id->value, $distributorEffective['sources']['platform.date_display_format']);
        self::assertSame($shop->id->value, $reader->forOwner($shop)['sources']['platform.date_display_format']);

        try {
            $writer->set($shop, 'platform.date_display_format', 'MM/DD/YYYY', 1,
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'reject invalid date setting');
            self::fail('An unsupported business presentation value was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid setting value.', $exception->getMessage());
        }
        try {
            $writer->set($shop, 'platform.date_display_format', 'DD/MM/YYYY', 0,
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'reject stale date setting');
            self::fail('A stale business presentation revision was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business presentation setting is stale.', $exception->getMessage());
        }
        $this->denyChanges = true;
        try {
            $writer->set($organization, 'platform.date_display_format', 'YYYY-MM-DD', 1,
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'reject unauthorized date setting');
            self::fail('An unauthorized business presentation change was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Synthetic configuration permission denied.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('business_presentation_setting_revisions')
            ->where('scope_id', $organization->id->value)->where('setting_key', 'platform.date_display_format')->count());
    }

    public function test_business_presentation_operation_authenticates_exact_scope_before_persisting(): void
    {
        $this->installedPortal();
        $provider = $this->activeBusiness('provider');
        $actor = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'provider', $provider->id, 'configuration',
        );
        $session = CanonicalIdentifier::generate();
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::once())->method('businessGrant')->with(
            $actor, $session, 'synthetic-session-secret', 'configuration.update', $provider->id,
        )->willReturn(new EffectiveGrant('role_assignment', 'synthetic-current-grant'));
        $settings = new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
            app(\App\Shared\Configuration\TypedConfiguration::class), $this,
            new ExecutionTransaction(new EventRegistry),
        ));
        $operation = new AuthorizedBusinessPresentationSettingsOperations($authorization, $settings);

        self::assertSame(1, $operation->set(
            $actor, $session, 'synthetic-session-secret', $provider,
            'platform.time_display_format', '24-hour', 0, CanonicalIdentifier::generate(),
            'set authenticated provider time format',
        ));
        self::assertDatabaseHas('business_presentation_setting_revisions', [
            'scope_id' => $provider->id->value, 'scope_kind' => 'provider',
            'setting_key' => 'platform.time_display_format', 'revision' => 1,
        ]);
    }

    public function test_business_presentation_operation_denial_writes_no_revision(): void
    {
        $this->installedPortal();
        $organization = $this->activeBusiness('organization');
        $actor = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'organization',
            $organization->id, 'configuration',
        );
        $session = CanonicalIdentifier::generate();
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::once())->method('businessGrant')->with(
            $actor, $session, 'synthetic-session-secret', 'configuration.update', $organization->id,
        )->willThrowException(new InvalidArgumentException('Synthetic current authority denied.'));
        $settings = new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
            app(\App\Shared\Configuration\TypedConfiguration::class), $this,
            new ExecutionTransaction(new EventRegistry),
        ));

        try {
            (new AuthorizedBusinessPresentationSettingsOperations($authorization, $settings))->set(
                $actor, $session, 'synthetic-session-secret', $organization,
                'platform.date_display_format', 'YYYY-MM-DD', 0, CanonicalIdentifier::generate(),
                'reject unauthorized business setting',
            );
            self::fail('A denied business setting operation reached persistence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Synthetic current authority denied.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('business_presentation_setting_revisions')
            ->where('scope_id', $organization->id->value)->count());
        self::assertSame([], $this->verified);
    }

    public function test_business_presentation_operation_binds_organization_and_unit_targets(): void
    {
        $this->installedPortal();
        $organization = $this->activeBusiness('organization');
        $unit = $this->activeBusiness('shop', $organization);
        $organizationActor = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'organization',
            $organization->id, 'configuration',
        );
        $unitActor = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'unit', $unit->id, 'configuration',
        );
        $organizationSession = CanonicalIdentifier::generate();
        $unitSession = CanonicalIdentifier::generate();
        $seen = [];
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::exactly(2))->method('businessGrant')->willReturnCallback(
            function (
                TrustedContext $actor,
                CanonicalIdentifier $session,
                string $secret,
                string $operation,
                CanonicalIdentifier $target,
            ) use (&$seen): EffectiveGrant {
                $seen[] = [$actor->kind, $session->value, $target->value];
                self::assertSame('synthetic-session-secret', $secret);
                self::assertSame('configuration.update', $operation);

                return new EffectiveGrant('role_assignment', 'synthetic-current-grant');
            },
        );
        $operation = new AuthorizedBusinessPresentationSettingsOperations($authorization,
            new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
                app(\App\Shared\Configuration\TypedConfiguration::class), $this,
                new ExecutionTransaction(new EventRegistry),
            )));

        self::assertSame(1, $operation->set(
            $organizationActor, $organizationSession, 'synthetic-session-secret', $organization,
            'platform.week_start_day', 'Sunday', 0, CanonicalIdentifier::generate(),
            'set authenticated organization week start',
        ));
        self::assertSame(1, $operation->set(
            $unitActor, $unitSession, 'synthetic-session-secret', $unit,
            'platform.date_display_format', 'YYYY-MM-DD', 0, CanonicalIdentifier::generate(),
            'set authenticated unit date format',
        ));

        self::assertSame([
            ['organization', $organizationSession->value, $organization->id->value],
            ['unit', $unitSession->value, $unit->id->value],
        ], $seen);
        self::assertDatabaseHas('business_presentation_setting_revisions', [
            'scope_id' => $organization->id->value, 'scope_kind' => 'organization',
            'setting_key' => 'platform.week_start_day', 'revision' => 1,
        ]);
        self::assertDatabaseHas('business_presentation_setting_revisions', [
            'scope_id' => $unit->id->value, 'scope_kind' => 'shop',
            'setting_key' => 'platform.date_display_format', 'revision' => 1,
        ]);
    }

    public function test_main_portal_gateway_binds_installed_account_and_persists_business_override(): void
    {
        $portal = $this->installedPortal();
        $target = DB::table('main_portal_identity')->where('id', $portal->value)->value('target_id');
        self::assertIsString($target);
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $organization = $this->activeBusiness('organization');
        $at = now('UTC');
        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => 'synthetic-'.str_replace('-', '', $account->value).'@example.test',
            'state' => 'Active', 'version' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('main_account_bindings')->insert([
            'user_id' => $account->value, 'portal_id' => $portal->value, 'created_at' => $at,
        ]);
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::once())->method('businessGrant')->with(
            self::callback(static fn (TrustedContext $actor): bool => $actor->kind === 'main'
                && $actor->context->value === $portal->value && $actor->account->value === $account->value),
            $session,
            'synthetic-session-secret',
            'configuration.update',
            $organization->id,
        )->willReturn(new EffectiveGrant('role_assignment', 'synthetic-current-grant'));
        $operations = new AuthorizedBusinessPresentationSettingsOperations($authorization,
            new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
                app(\App\Shared\Configuration\TypedConfiguration::class), $this,
                new ExecutionTransaction(new EventRegistry),
            )));
        $gateway = new MainPortalBusinessPresentationSettingsGateway(new MainPortalInstallationAccess, $operations);

        self::assertSame(1, $gateway->set(
            CanonicalIdentifier::fromString($target),
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 4),
            $account,
            $session,
            'synthetic-session-secret',
            'organization',
            $organization->id,
            'platform.date_display_format',
            'YYYY-MM-DD',
            0,
            CanonicalIdentifier::generate(),
            'set organization date preference',
        ));
        self::assertDatabaseHas('business_presentation_setting_revisions', [
            'scope_id' => $organization->id->value,
            'scope_kind' => 'organization',
            'setting_key' => 'platform.date_display_format',
            'revision' => 1,
        ]);
    }

    public function test_business_account_gateway_requires_current_unit_association_before_unit_write(): void
    {
        $organization = $this->activeBusiness('organization');
        $unit = $this->activeBusiness('shop', $organization);
        $account = CanonicalIdentifier::generate();
        $session = CanonicalIdentifier::generate();
        $at = now('UTC');
        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => 'synthetic-'.str_replace('-', '', $account->value).'@example.test',
            'state' => 'Active', 'version' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('customer_account_bindings')->insert([
            'user_id' => $account->value, 'organization_id' => $organization->id->value, 'created_at' => $at,
        ]);
        DB::table('user_business_associations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'user_id' => $account->value,
            'unit_id' => $unit->id->value,
            'created_at' => $at,
        ]);
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::once())->method('businessGrant')->with(
            self::callback(static fn (TrustedContext $actor): bool => $actor->kind === 'unit'
                && $actor->context->value === $unit->id->value && $actor->account->value === $account->value),
            $session,
            'synthetic-session-secret',
            'configuration.update',
            $unit->id,
        )->willReturn(new EffectiveGrant('role_assignment', 'synthetic-current-grant'));
        $settings = new BusinessAccountPresentationSettingsGateway(new AuthorizedBusinessPresentationSettingsOperations(
            $authorization,
            new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
                app(\App\Shared\Configuration\TypedConfiguration::class), $this,
                new ExecutionTransaction(new EventRegistry),
            )),
        ));

        self::assertSame(1, $settings->set(
            CanonicalIngress::fromVerifiedMapping('shop.example.test', 'shop.example.test', 'organization', 4),
            $account,
            $session,
            'synthetic-session-secret',
            'shop',
            $unit->id,
            'platform.date_display_format',
            'YYYY-MM-DD',
            0,
            CanonicalIdentifier::generate(),
            'set associated shop date preference',
        ));
        self::assertDatabaseHas('business_presentation_setting_revisions', [
            'scope_id' => $unit->id->value,
            'scope_kind' => 'shop',
            'setting_key' => 'platform.date_display_format',
            'revision' => 1,
        ]);
    }

    public function test_business_account_gateway_resolves_provider_and_customer_bindings_independently(): void
    {
        $provider = $this->activeBusiness('provider');
        $organization = $this->activeBusiness('organization');
        $providerAccount = CanonicalIdentifier::generate();
        $organizationAccount = CanonicalIdentifier::generate();
        $providerSession = CanonicalIdentifier::generate();
        $organizationSession = CanonicalIdentifier::generate();
        $at = now('UTC');
        foreach ([$providerAccount, $organizationAccount] as $account) {
            DB::table('user_masters')->insert([
                'id' => $account->value, 'email' => 'synthetic-'.str_replace('-', '', $account->value).'@example.test',
                'state' => 'Active', 'version' => 1, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        DB::table('provider_account_bindings')->insert([
            'user_id' => $providerAccount->value, 'provider_id' => $provider->id->value, 'created_at' => $at,
        ]);
        DB::table('customer_account_bindings')->insert([
            'user_id' => $organizationAccount->value, 'organization_id' => $organization->id->value,
            'created_at' => $at,
        ]);
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::exactly(2))->method('businessGrant')->willReturnCallback(
            function (TrustedContext $actor, CanonicalIdentifier $session, string $secret,
                string $operation, CanonicalIdentifier $target) use (
                $provider, $organization, $providerAccount, $organizationAccount,
                $providerSession, $organizationSession,
            ): EffectiveGrant {
                self::assertSame('synthetic-session-secret', $secret);
                self::assertSame('configuration.update', $operation);
                $expected = $target->value === $provider->id->value
                    ? ['provider', $providerAccount->value, $providerSession->value, $provider->id->value]
                    : ['organization', $organizationAccount->value, $organizationSession->value, $organization->id->value];
                self::assertSame(array_slice($expected, 0, 3), [$actor->kind, $actor->account->value, $session->value]);
                self::assertSame($expected[3], $actor->context->value);

                return new EffectiveGrant('role_assignment', 'synthetic-current-grant');
            },
        );
        $settings = new BusinessAccountPresentationSettingsGateway(new AuthorizedBusinessPresentationSettingsOperations(
            $authorization,
            new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
                app(\App\Shared\Configuration\TypedConfiguration::class), $this,
                new ExecutionTransaction(new EventRegistry),
            )),
        ));

        self::assertSame(1, $settings->set(
            CanonicalIngress::fromVerifiedMapping('provider.example.test', 'provider.example.test', 'provider', 4),
            $providerAccount, $providerSession, 'synthetic-session-secret', 'provider', $provider->id,
            'platform.time_display_format', '24-hour', 0, CanonicalIdentifier::generate(),
            'set provider time preference',
        ));
        self::assertSame(1, $settings->set(
            CanonicalIngress::fromVerifiedMapping('organization.example.test', 'organization.example.test', 'organization', 4),
            $organizationAccount, $organizationSession, 'synthetic-session-secret', 'organization', $organization->id,
            'platform.week_start_day', 'Sunday', 0, CanonicalIdentifier::generate(),
            'set organization week start',
        ));
    }

    public function test_business_account_gateway_rejects_binding_used_on_another_ingress_kind(): void
    {
        $organization = $this->activeBusiness('organization');
        $account = CanonicalIdentifier::generate();
        $at = now('UTC');
        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => 'synthetic-'.str_replace('-', '', $account->value).'@example.test',
            'state' => 'Active', 'version' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('customer_account_bindings')->insert([
            'user_id' => $account->value, 'organization_id' => $organization->id->value, 'created_at' => $at,
        ]);
        $authorization = $this->createMock(CentralAuthorization::class);
        $authorization->expects(self::never())->method('businessGrant');
        $authority = $this->createMock(AuthorityChangeGuard::class);
        $authority->expects(self::never())->method('verify');
        $settings = new BusinessAccountPresentationSettingsGateway(new AuthorizedBusinessPresentationSettingsOperations(
            $authorization,
            new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
                app(\App\Shared\Configuration\TypedConfiguration::class), $authority,
                new ExecutionTransaction(new EventRegistry),
            )),
        ));

        try {
            $settings->set(
                CanonicalIngress::fromVerifiedMapping('provider.example.test', 'provider.example.test', 'provider', 4),
                $account,
                CanonicalIdentifier::generate(),
                'synthetic-session-secret',
                'organization',
                $organization->id,
                'platform.date_display_format',
                'YYYY-MM-DD',
                0,
                CanonicalIdentifier::generate(),
                'reject organization account on provider ingress',
            );
            self::fail('An organization binding was accepted on a Provider ingress.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business presentation account context is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('business_presentation_setting_revisions')
            ->where('scope_id', $organization->id->value)->count());
    }

    public function test_authenticated_business_setting_gateway_binds_provider_organization_and_unit_scopes(): void
    {
        $portal = $this->installedPortal();
        $provider = $this->activeBusiness('provider');
        $organization = $this->activeBusiness('organization');
        $sibling = $this->activeBusiness('organization');
        $unit = $this->activeBusiness('shop', $organization);
        $siblingUnit = $this->activeBusiness('shop', $organization);
        $writer = new BusinessPresentationSettingsGateway(new BusinessPresentationSettings(
            app(\App\Shared\Configuration\TypedConfiguration::class),
            $this,
            new ExecutionTransaction(new EventRegistry),
        ));

        $providerContext = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'provider', $provider->id, 'configuration',
        );
        self::assertSame(1, $writer->set($providerContext, $provider, 'platform.time_display_format',
            '24-hour', 0, CanonicalIdentifier::generate(), 'set own provider format'));

        $organizationContext = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'organization',
            $organization->id, 'configuration',
        );
        self::assertSame(1, $writer->set($organizationContext, $organization, 'platform.week_start_day',
            'Sunday', 0, CanonicalIdentifier::generate(), 'set own organization week start'));
        self::assertSame(1, $writer->set($organizationContext, $unit, 'platform.week_start_day',
            'Saturday', 0, CanonicalIdentifier::generate(), 'set direct unit week start'));
        $unitContext = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'unit', $unit->id, 'configuration',
        );
        self::assertSame(1, $writer->set($unitContext, $unit, 'platform.date_display_format',
            'YYYY-MM-DD', 0, CanonicalIdentifier::generate(), 'set own unit date format'));

        foreach ([[$organizationContext, $sibling], [$providerContext, $organization],
            [$organizationContext, $provider], [$unitContext, $siblingUnit]] as [$context, $scope]) {
            try {
                $writer->set($context, $scope, 'platform.date_display_format', 'YYYY-MM-DD', 0,
                    CanonicalIdentifier::generate(), 'reject cross-scope setting write');
                self::fail('A business setting write crossed its authenticated context boundary.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Business presentation setting scope is unavailable.', $exception->getMessage());
            }
        }

        $wrongPurposeContext = TrustedContext::fromVerifiedFacts(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'unit', $unit->id, 'support',
        );
        try {
            $writer->set($wrongPurposeContext, $unit, 'platform.date_display_format', 'DD/MM/YYYY', 0,
                CanonicalIdentifier::generate(), 'reject non-configuration trusted context');
            self::fail('A trusted context for another purpose changed configuration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business presentation setting context is unavailable.', $exception->getMessage());
        }

        self::assertSame(4, count($this->verified));
        self::assertSame($provider->id->value, $this->verified[0]['after']['scope_id']);
        self::assertSame($organization->id->value, $this->verified[1]['after']['scope_id']);
        self::assertSame($unit->id->value, $this->verified[2]['after']['scope_id']);
        self::assertSame($unit->id->value, $this->verified[3]['after']['scope_id']);
        self::assertSame(0, DB::table('business_presentation_setting_revisions')
            ->where('scope_id', $sibling->id->value)->count());
        self::assertSame(0, DB::table('business_presentation_setting_revisions')
            ->where('scope_id', $siblingUnit->id->value)->count());
        self::assertTrue(DB::table('main_portal_identity')->where('id', $portal->value)->exists());
    }

    public function test_provider_organization_and_unit_resolve_time_and_week_settings_without_cross_scope_leakage(): void
    {
        $portal = $this->installedPortal();
        $typed = app(\App\Shared\Configuration\TypedConfiguration::class);
        $writer = new BusinessPresentationSettings($typed, $this, new ExecutionTransaction(new EventRegistry));
        $provider = $this->activeBusiness('provider');
        $organization = $this->activeBusiness('organization');
        $unit = $this->activeBusiness('shop', $organization);

        self::assertSame($portal->value, DB::table('main_portal_identity')->value('id'));
        self::assertSame(1, $writer->set($provider, 'platform.time_display_format', '24-hour', 0,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'set provider time format'));
        self::assertSame(1, $writer->set($organization, 'platform.week_start_day', 'Sunday', 0,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'set organization week start'));

        $reader = new DatabaseMainPortalPresentationSettingReader($typed);
        $providerSettings = $reader->forOwner($provider);
        $organizationSettings = $reader->forOwner($organization);
        $unitSettings = $reader->forOwner($unit);
        self::assertSame('24-hour', $providerSettings['settings']['platform.time_display_format']->value);
        self::assertSame($provider->id->value, $providerSettings['sources']['platform.time_display_format']);
        self::assertSame('12-hour AM/PM', $organizationSettings['settings']['platform.time_display_format']->value);
        self::assertSame('12-hour AM/PM', $unitSettings['settings']['platform.time_display_format']->value);
        self::assertSame('Sunday', $organizationSettings['settings']['platform.week_start_day']->value);
        self::assertSame($organization->id->value, $unitSettings['sources']['platform.week_start_day']);
        self::assertSame(1, $unitSettings['revisions']['platform.week_start_day'][$organization->id->value]);

        self::assertSame(1, $writer->set($unit, 'platform.week_start_day', 'Saturday', 0,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'set unit week start'));
        $unitSettings = $reader->forOwner($unit);
        self::assertSame('Saturday', $unitSettings['settings']['platform.week_start_day']->value);
        self::assertSame($unit->id->value, $unitSettings['sources']['platform.week_start_day']);
        self::assertSame('Sunday', $reader->forOwner($organization)['settings']['platform.week_start_day']->value);
        self::assertSame('Monday', $reader->forOwner($provider)['settings']['platform.week_start_day']->value);
    }

    public function test_business_presentation_scope_kind_must_match_the_authoritative_entity(): void
    {
        $this->installedPortal();
        $typed = app(\App\Shared\Configuration\TypedConfiguration::class);
        $provider = $this->activeBusiness('provider');
        $writer = new BusinessPresentationSettings($typed, $this, new ExecutionTransaction(new EventRegistry));
        $reader = new DatabaseMainPortalPresentationSettingReader($typed);

        try {
            $writer->set(new RoleOwner('organization', $provider->id), 'platform.date_display_format',
                'YYYY-MM-DD', 0, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
                'reject mismatched configuration owner');
            self::fail('A provider identifier was accepted as an Organization setting scope.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Active business presentation scope is unavailable.', $exception->getMessage());
        }

        try {
            $reader->forOwner(new RoleOwner('organization', $provider->id));
            self::fail('A provider identifier was accepted as an Organization presentation owner.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Active platform presentation owner is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('business_presentation_setting_revisions')->count());
        self::assertSame([], $this->verified);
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

    private function activeBusiness(string $kind, ?RoleOwner $parent = null): RoleOwner
    {
        $isUnit = in_array($kind, ['distributor', 'shop'], true);
        if (! in_array($kind, ['provider', 'organization', 'distributor', 'shop'], true)
            || $isUnit !== ($parent !== null) || ($parent !== null && $parent->type !== 'organization')) {
            throw new InvalidArgumentException('Invalid synthetic business parent.');
        }
        $owner = new RoleOwner($kind, CanonicalIdentifier::generate());
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        $at = now('UTC');
        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Synthetic presentation business', 'legal_form' => 'Company',
            'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Synthetic presentation business',
            'legal_identity_id' => $legal->value, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('business_entities')->insert([
            'id' => $owner->id->value, 'kind' => $kind,
            'parent_organization_id' => $parent?->id->value,
            'professional_identity_id' => $professional->value, 'state' => 'Draft', 'version' => 1,
            'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('business_entities')->where('id', $owner->id->value)->update([
            'state' => 'Active', 'version' => 2,
            'lifecycle_operation_id' => CanonicalIdentifier::generate()->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate presentation fixture',
            'lifecycle_effective_at' => $at, 'updated_at' => $at,
        ]);

        return $owner;
    }
}
