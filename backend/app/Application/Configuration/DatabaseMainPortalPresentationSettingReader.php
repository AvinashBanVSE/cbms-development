<?php

declare(strict_types=1);

namespace App\Application\Configuration;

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
     * @return array{scope:CanonicalIdentifier,settings:array<string,EffectiveSetting>,revisions:array<string,array<string,int>>}
     */
    public function inherited(string $context): array
    {
        if (! in_array($context, ['provider', 'organization', 'unit'], true)) {
            throw new InvalidArgumentException('Inherited Main Portal presentation context is unavailable.');
        }

        return DB::transaction(function () use ($context): array {
            SecurityChangeFence::acquire();
            if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new InvalidArgumentException('Main Portal presentation settings require a current database snapshot.');
            }
            $portal = DB::table('main_portal_identity as portal')
                ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
                ->where('control.state', 'installed')->sharedLock()->value('portal.id');
            if (! is_string($portal)) {
                throw new InvalidArgumentException('Installed Main Portal presentation scope is unavailable.');
            }
            $scope = CanonicalIdentifier::fromString($portal);
            $parent = $this->read($scope);
            $settings = [];
            $revisions = [];
            foreach ($parent as $key => $setting) {
                $settings[$key] = $this->configuration->resolve($key, $context, parent: $setting);
                $revisions[$key] = [$scope->value => $setting->source === 'default' ? 0 : $setting->valueVersion];
            }

            return ['scope' => $scope, 'settings' => $settings, 'revisions' => $revisions];
        }, 3);
    }

    private function definition(string $key): \App\Shared\Configuration\SettingDefinition
    {
        $definition = $this->configuration->definition($key);
        if ($definition->owner !== 'platform' || ! $definition->overridable
            || ! in_array('main', $definition->contexts, true)) {
            throw new InvalidArgumentException('Setting is outside Main Portal presentation ownership.');
        }

        return $definition;
    }
}
