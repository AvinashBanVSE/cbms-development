<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Configuration\EffectiveSetting;
use App\Shared\Configuration\TypedConfiguration;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Main Portal owner for persisted, versioned date/time presentation defaults. */
final readonly class MainPortalPresentationSettings
{
    private const KEYS = [
        'platform.date_display_format',
        'platform.time_display_format',
        'platform.week_start_day',
    ];

    public function __construct(
        private TypedConfiguration $configuration,
        private AuthorityChangeGuard $authority,
        private ExecutionTransaction $execution,
    ) {}

    /** @return array<string,EffectiveSetting> */
    public function read(CanonicalIdentifier $portal): array
    {
        return (new DatabaseMainPortalPresentationSettingReader($this->configuration))->read($portal);
    }

    public function set(
        CanonicalIdentifier $portal,
        string $key,
        mixed $value,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): int {
        if (! in_array($key, self::KEYS, true) || $expectedRevision < 0 || $expectedRevision === PHP_INT_MAX
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Main Portal presentation setting change is unavailable.');
        }
        $definition = $this->definition($key);
        $validated = $definition->validate($value);

        return DB::transaction(function () use ($portal, $key, $validated, $expectedRevision, $actor, $requestKey, $reason, $definition): int {
            $this->serializeRead();
            $this->requireInstalledPortal($portal);
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                'main-portal-presentation-setting:'.$portal->value.':'.$key,
            ]);
            $before = [
                'portal_id' => $portal->value,
                'setting_key' => $key,
                'expected_revision' => $expectedRevision,
            ];
            $after = [
                'portal_id' => $portal->value,
                'setting_key' => $key,
                'definition_version' => $definition->version,
                'value' => $validated,
            ];
            $this->authority->verify('configuration.update', $actor, $before, $after, $reason);
            $fingerprint = hash('sha256', json_encode([$portal->value, $key, $definition->version,
                $validated, $expectedRevision, $reason], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $outcome = $this->execution->execute(
                'configuration', 'configuration.update', $portal->value, $requestKey->value,
                $fingerprint, $actor->value,
                function (string $attempt) use ($portal, $key, $validated, $expectedRevision, $actor, $reason, $definition): ExecutionOutcome {
                    $current = DB::table('main_portal_presentation_setting_revisions')
                        ->where('portal_id', $portal->value)->where('setting_key', $key)
                        ->orderByDesc('revision')->lockForUpdate()->first(['revision', 'definition_version']);
                    $currentRevision = $current === null ? 0 : (int) $current->revision;
                    if ($currentRevision !== $expectedRevision
                        || ($current !== null && (int) $current->definition_version !== $definition->version)) {
                        throw new InvalidArgumentException('Main Portal presentation setting is stale.');
                    }
                    $revision = $expectedRevision + 1;
                    DB::table('main_portal_presentation_setting_revisions')->insert([
                        'portal_id' => $portal->value,
                        'setting_key' => $key,
                        'revision' => $revision,
                        'definition_version' => $definition->version,
                        'value' => json_encode($validated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'attempt_id' => $attempt,
                        'actor_reference' => $actor->value,
                        'reason' => $reason,
                        'recorded_at' => now('UTC'),
                    ]);

                    return new ExecutionOutcome('revision:'.$revision, [
                        'portal_id' => $portal->value, 'setting_key' => $key,
                        'setting_revision' => $revision, 'definition_version' => $definition->version,
                        'value' => $validated,
                    ]);
                },
            );
            if (preg_match('/^revision:([1-9][0-9]*)$/D', $outcome, $matches) !== 1
                || (string) (int) $matches[1] !== $matches[1]) {
                throw new InvalidArgumentException('Main Portal presentation setting outcome is unavailable.');
            }

            return (int) $matches[1];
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

    private function requireInstalledPortal(CanonicalIdentifier $portal): void
    {
        $installed = DB::table('main_portal_identity as portal')
            ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
            ->where('portal.id', $portal->value)->where('control.state', 'installed')
            ->sharedLock()->exists();
        if (! $installed) {
            throw new InvalidArgumentException('Installed Main Portal presentation scope is unavailable.');
        }
    }

    private function serializeRead(): void
    {
        SecurityChangeFence::acquire();
        if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
            throw new InvalidArgumentException('Main Portal presentation settings require a current database snapshot.');
        }
    }
}
