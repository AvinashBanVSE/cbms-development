<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\RoleOwner;
use App\Shared\Configuration\EffectiveSetting;
use App\Shared\Configuration\TypedConfiguration;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Reads current Main Portal presentation values from audited history or exact registered defaults. */
final readonly class DatabaseMainPortalPresentationSettingReader
{
    private const KEYS = [
        'platform.date_display_format',
        'platform.time_display_format',
        'platform.week_start_day',
    ];

    public function __construct(private TypedConfiguration $configuration) {}

    /** @return array<string,EffectiveSetting> */
    public function read(CanonicalIdentifier $portal): array
    {
        return DB::transaction(function () use ($portal): array {
            SecurityChangeFence::acquire();
            if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new InvalidArgumentException('Main Portal presentation settings require a current database snapshot.');
            }
            $installed = DB::table('main_portal_identity as portal')
                ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
                ->where('portal.id', $portal->value)->where('control.state', 'installed')
                ->sharedLock()->exists();
            if (! $installed) {
                throw new InvalidArgumentException('Installed Main Portal presentation scope is unavailable.');
            }
            $rows = DB::table('main_portal_presentation_setting_revisions')
                ->where('portal_id', $portal->value)->whereIn('setting_key', self::KEYS)
                ->orderBy('setting_key')->orderByDesc('revision')->get();
            $latest = [];
            foreach ($rows as $row) {
                $key = (string) $row->setting_key;
                if (isset($latest[$key])) {
                    continue;
                }
                $definition = $this->definition($key);
                if ((int) $row->definition_version !== $definition->version) {
                    throw new InvalidArgumentException('Main Portal presentation setting definition is stale.');
                }
                try {
                    $value = json_decode((string) $row->value, true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new InvalidArgumentException('Main Portal presentation setting is unavailable.', previous: $exception);
                }
                $latest[$key] = new EffectiveSetting(
                    $key, $definition->validate($value), 'override', $definition->version, (int) $row->revision,
                );
            }
            $resolved = [];
            foreach (self::KEYS as $key) {
                $resolved[$key] = $latest[$key] ?? $this->configuration->resolve($key, 'main');
            }

            return $resolved;
        }, 3);
    }

    /**
     * Resolve the exact registered presentation chain for one active owner.
     * Provider settings are independent from customer-business settings; only
     * a unit inherits from its direct Organization parent.
     *
     * @return array{settings:array<string,EffectiveSetting>,sources:array<string,string>,revisions:array<string,array<string,int>>}
     */
    public function forOwner(RoleOwner $owner): array
    {
        if ($owner->type === 'main') {
            $settings = $this->read($owner->id);
            $sources = [];
            $revisions = [];
            foreach ($settings as $key => $setting) {
                $sources[$key] = $owner->id->value;
                $revisions[$key] = [$owner->id->value => $setting->source === 'default' ? 0 : $setting->valueVersion];
            }

            return ['settings' => $settings, 'sources' => $sources, 'revisions' => $revisions];
        }
        if (! in_array($owner->type, ['provider', 'organization', 'distributor', 'shop'], true)) {
            throw new InvalidArgumentException('Platform presentation owner is unavailable.');
        }

        return DB::transaction(function () use ($owner): array {
            SecurityChangeFence::acquire();
            if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new InvalidArgumentException('Platform presentation settings require a current database snapshot.');
            }
            $business = DB::table('business_entities')->where('id', $owner->id->value)
                ->where('kind', $owner->type)->where('state', 'Active')->sharedLock()
                ->first(['id', 'kind', 'parent_organization_id']);
            if ($business === null) {
                throw new InvalidArgumentException('Active platform presentation owner is unavailable.');
            }

            $root = DB::table('main_portal_identity as portal')
                ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
                ->where('control.state', 'installed')->sharedLock()->value('portal.id');
            if (! is_string($root)) {
                throw new InvalidArgumentException('Installed Main Portal presentation scope is unavailable.');
            }
            $rootId = CanonicalIdentifier::fromString($root);
            $context = in_array($owner->type, ['distributor', 'shop'], true) ? 'unit' : $owner->type;
            $rootSettings = $this->read($rootId);
            $effective = [];
            foreach ($rootSettings as $key => $setting) {
                $effective[$key] = $this->configuration->resolve($key, $context, parent: $setting);
            }
            $sources = array_fill_keys(array_keys($effective), $root);
            $revisions = [];
            foreach ($rootSettings as $key => $setting) {
                $revisions[$key] = [$root => $setting->source === 'default' ? 0 : $setting->valueVersion];
            }

            $chain = [];
            if ($owner->type === 'distributor' || $owner->type === 'shop') {
                $parent = $business->parent_organization_id;
                if (! is_string($parent) || ! DB::table('business_entities')->where('id', $parent)
                    ->where('kind', 'organization')->where('state', 'Active')->sharedLock()->exists()) {
                    throw new InvalidArgumentException('Direct Organization presentation parent is unavailable.');
                }
                $chain[] = ['id' => $parent, 'kind' => 'organization'];
            }
            $chain[] = ['id' => $owner->id->value, 'kind' => $owner->type];

            foreach ($chain as $scope) {
                $rows = DB::table('business_presentation_setting_revisions')
                    ->where('scope_id', $scope['id'])->where('scope_kind', $scope['kind'])
                    ->orderBy('setting_key')->orderByDesc('revision')->get();
                $latest = [];
                foreach ($rows as $row) {
                    $key = (string) $row->setting_key;
                    if (isset($latest[$key])) {
                        continue;
                    }
                    $definition = $this->definition($key);
                    if ((int) $row->definition_version !== $definition->version) {
                        throw new InvalidArgumentException('Business presentation setting definition is stale.');
                    }
                    try {
                        $value = json_decode((string) $row->value, true, flags: JSON_THROW_ON_ERROR);
                    } catch (JsonException $exception) {
                        throw new InvalidArgumentException('Business presentation setting is unavailable.', previous: $exception);
                    }
                    $latest[$key] = ['value' => $definition->validate($value), 'revision' => (int) $row->revision];
                }
                foreach ($latest as $key => $local) {
                    $effective[$key] = $this->configuration->resolve($key, $context, parent: $effective[$key],
                        local: ['value' => $local['value'], 'version' => $local['revision']]);
                    $sources[$key] = $scope['id'];
                    $revisions[$key][$scope['id']] = $local['revision'];
                }
            }

            return ['settings' => $effective, 'sources' => $sources, 'revisions' => $revisions];
        }, 3);
    }

    private function definition(string $key): \App\Shared\Configuration\SettingDefinition
    {
        $definition = $this->configuration->definition($key);
        if ($definition->owner !== 'platform' || ! $definition->overridable
            || ! in_array('main', $definition->contexts, true)) {
            throw new InvalidArgumentException('Setting is outside platform presentation ownership.');
        }

        return $definition;
    }
}
