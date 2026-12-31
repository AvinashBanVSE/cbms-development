<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\RoleOwner;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Configuration\TypedConfiguration;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Audited, versioned provider and customer-business presentation overrides. */
final readonly class BusinessPresentationSettings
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

    public function set(
        RoleOwner $scope,
        string $key,
        mixed $value,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): int {
        $context = in_array($scope->type, ['distributor', 'shop'], true) ? 'unit' : $scope->type;
        if (! in_array($scope->type, ['provider', 'organization', 'distributor', 'shop'], true)
            || ! in_array($key, self::KEYS, true) || $expectedRevision < 0 || $expectedRevision === PHP_INT_MAX
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Business presentation setting change is unavailable.');
        }
        $definition = $this->configuration->definition($key);
        if ($definition->owner !== 'platform' || ! $definition->overridable
            || ! in_array($context, $definition->contexts, true)) {
            throw new InvalidArgumentException('Setting is outside business presentation ownership.');
        }
        $validated = $definition->validate($value);

        return DB::transaction(function () use (
            $scope, $context, $key, $validated, $expectedRevision, $actor, $requestKey, $reason, $definition,
        ): int {
            SecurityChangeFence::acquire();
            if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new InvalidArgumentException('Business presentation settings require a current database snapshot.');
            }
            $entity = DB::table('business_entities')->where('id', $scope->id->value)
                ->where('kind', $scope->type)->where('state', 'Active')->sharedLock()->first(['id', 'parent_organization_id']);
            if ($entity === null) {
                throw new InvalidArgumentException('Active business presentation scope is unavailable.');
            }
            $installedPortal = DB::table('main_portal_identity as portal')
                ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
                ->where('control.state', 'installed')->sharedLock()->value('portal.id');
            if (! is_string($installedPortal)) {
                throw new InvalidArgumentException('Installed Main Portal presentation scope is unavailable.');
            }
            if (in_array($scope->type, ['distributor', 'shop'], true)) {
                $parent = $entity->parent_organization_id;
                if (! is_string($parent) || ! DB::table('business_entities')->where('id', $parent)
                    ->where('kind', 'organization')->where('state', 'Active')->sharedLock()->exists()) {
                    throw new InvalidArgumentException('Direct Organization presentation parent is unavailable.');
                }
            }

            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                'business-presentation-setting:'.$scope->type.':'.$scope->id->value.':'.$key,
            ]);
            $before = [
                'scope_kind' => $scope->type, 'scope_id' => $scope->id->value,
                'setting_key' => $key, 'expected_revision' => $expectedRevision,
            ];
            $after = [
                ...$before, 'definition_version' => $definition->version, 'value' => $validated,
                'parent_scope_kind' => in_array($scope->type, ['distributor', 'shop'], true) ? 'organization' : 'main',
                'parent_scope_id' => in_array($scope->type, ['distributor', 'shop'], true)
                    ? (string) $entity->parent_organization_id : $installedPortal,
            ];
            $this->authority->verify('configuration.update', $actor, $before, $after, $reason);
            $fingerprint = hash('sha256', json_encode([
                $scope->type, $scope->id->value, $key, $definition->version, $validated, $expectedRevision, $reason,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $outcome = $this->execution->execute(
                'configuration', 'configuration.update', $scope->id->value, $requestKey->value,
                $fingerprint, $actor->value,
                function (string $attempt) use ($scope, $key, $validated, $expectedRevision, $actor, $reason, $definition): ExecutionOutcome {
                    $current = DB::table('business_presentation_setting_revisions')
                        ->where('scope_id', $scope->id->value)->where('scope_kind', $scope->type)
                        ->where('setting_key', $key)->orderByDesc('revision')->lockForUpdate()
                        ->first(['revision', 'definition_version']);
                    $currentRevision = $current === null ? 0 : (int) $current->revision;
                    if ($currentRevision !== $expectedRevision
                        || ($current !== null && (int) $current->definition_version !== $definition->version)) {
                        throw new InvalidArgumentException('Business presentation setting is stale.');
                    }
                    $revision = $expectedRevision + 1;
                    DB::table('business_presentation_setting_revisions')->insert([
                        'scope_id' => $scope->id->value, 'scope_kind' => $scope->type,
                        'setting_key' => $key, 'revision' => $revision,
                        'definition_version' => $definition->version,
                        'value' => json_encode($validated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'override_eligible' => true, 'attempt_id' => $attempt,
                        'actor_reference' => $actor->value, 'reason' => $reason, 'recorded_at' => now('UTC'),
                    ]);

                    return new ExecutionOutcome('revision:'.$revision, [
                        'scope_kind' => $scope->type, 'scope_id' => $scope->id->value,
                        'setting_key' => $key, 'setting_revision' => $revision,
                        'definition_version' => $definition->version, 'value' => $validated,
                    ]);
                },
            );
            if (preg_match('/^revision:([1-9][0-9]*)$/D', $outcome, $matches) !== 1
                || (string) (int) $matches[1] !== $matches[1]) {
                throw new InvalidArgumentException('Business presentation setting outcome is unavailable.');
            }

            return (int) $matches[1];
        }, 3);
    }
}
