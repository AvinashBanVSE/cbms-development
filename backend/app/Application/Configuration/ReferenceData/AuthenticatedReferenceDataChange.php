<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/** Authenticates Main Portal reference-data changes before their approval safeguards run. */
final readonly class AuthenticatedReferenceDataChange implements AuthorityChangeGuard
{
    private const OPERATIONS = [
        'platform_reference_data.stage_import',
        'platform_reference_data.activate_snapshot',
    ];

    public function __construct(
        private CentralAuthorization $authorization,
        private TrustedContext $actor,
        private CanonicalIdentifier $session,
        #[SensitiveParameter] private string $secret,
        private AuthorityChangeGuard $safeguards,
    ) {}

    /** @param array<string,mixed> $before @param array<string,mixed> $after */
    public function verify(
        string $operation,
        ?CanonicalIdentifier $actor,
        array $before,
        array $after,
        string $reason,
    ): void {
        if (! in_array($operation, self::OPERATIONS, true)
            || $actor?->value !== $this->actor->account->value
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Reference-data operation is unavailable.');
        }
        SecurityChangeFence::assertHeld();

        $mainId = DB::table('main_portal_identity as portal')
            ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
            ->where('portal.slot', 1)->where('control.state', 'installed')->value('portal.id');
        if (! is_string($mainId) || $this->actor->kind !== 'main'
            || $this->actor->context->value !== $mainId) {
            throw new InvalidArgumentException('Main Portal reference-data authority is unavailable.');
        }
        $this->assertSnapshot($operation, $before, $after);

        $grant = $this->authorization->businessGrant(
            $this->actor,
            $this->session,
            $this->secret,
            'configuration.update',
            CanonicalIdentifier::fromString($mainId),
        );
        $this->safeguards->verify($operation, $actor, $before, [
            ...$after,
            'authority' => ['source' => $grant->source, 'reference' => $grant->id],
        ], $reason);
    }

    /** @param array<string,mixed> $before @param array<string,mixed> $after */
    private function assertSnapshot(string $operation, array $before, array $after): void
    {
        if ($operation === 'platform_reference_data.stage_import') {
            if ($before !== [] || ! $this->dataset($after['dataset'] ?? null)
                || ! is_int($after['version'] ?? null) || $after['version'] < 1
                || ! $this->sourceReference($after['source_reference'] ?? null)
                || ! $this->digest($after['source_digest'] ?? null)
                || ! $this->digest($after['batch_digest'] ?? null)
                || ! is_int($after['record_count'] ?? null) || $after['record_count'] < 1
                || $after['record_count'] > ReferenceDataImportBatch::MAX_RECORDS
                || ($after['state'] ?? null) !== 'staged'
                || array_diff(array_keys($after), [
                    'dataset', 'version', 'source_reference', 'source_digest', 'batch_digest', 'record_count', 'state',
                ]) !== []) {
                throw new InvalidArgumentException('Reference-data import authority binding is unavailable.');
            }

            return;
        }

        $previousVersion = $before['version'] ?? null;
        $previousActivation = $before['activation_reference'] ?? null;
        if (! $this->dataset($before['dataset'] ?? null) || ! $this->dataset($after['dataset'] ?? null)
            || $before['dataset'] !== $after['dataset']
            || ($previousVersion !== null && (! is_int($previousVersion) || $previousVersion < 1))
            || (($previousVersion === null) !== ($previousActivation === null))
            || ! is_int($after['version'] ?? null) || $after['version'] < 1
            || ($previousVersion !== null && $after['version'] < $previousVersion)
            || ! $this->nullableReference($previousActivation)
            || ! $this->reference($after['batch_reference'] ?? null)
            || ! $this->digest($after['batch_digest'] ?? null)
            || ! $this->reference($after['request_key'] ?? null)
            || array_diff(['dataset', 'version', 'activation_reference'], array_keys($before)) !== []
            || array_diff(array_keys($before), ['dataset', 'version', 'activation_reference']) !== []
            || array_diff(['dataset', 'version', 'batch_reference', 'batch_digest', 'request_key'], array_keys($after)) !== []
            || array_diff(array_keys($after), ['dataset', 'version', 'batch_reference', 'batch_digest', 'request_key']) !== []) {
            throw new InvalidArgumentException('Reference-data activation authority binding is unavailable.');
        }
    }

    private function dataset(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $value) === 1;
    }

    private function reference(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        try {
            CanonicalIdentifier::fromString($value);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function nullableReference(mixed $value): bool
    {
        return $value === null || $this->reference($value);
    }

    private function sourceReference(mixed $value): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value
            && mb_strlen($value) <= 250 && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
}
