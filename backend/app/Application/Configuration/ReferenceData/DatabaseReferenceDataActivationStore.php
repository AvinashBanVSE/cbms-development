<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Atomically advances the effective version pointer while retaining immutable activation history.
 * The supplied authority guard must enforce the registered operation's current authorization and approval policy.
 */
final readonly class DatabaseReferenceDataActivationStore implements ReferenceDataActivationStore
{
    private const BATCHES = 'platform_reference_data_import_batches';

    private const ACTIVATIONS = 'platform_reference_data_activations';

    private const ACTIVE = 'platform_reference_data_active_versions';

    public function __construct(private AuthorityChangeGuard $authority) {}

    public function activate(
        CanonicalIdentifier $batchReference,
        CanonicalIdentifier $actor,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): ReferenceDataActiveSnapshot {
        self::assertReason($reason);

        return DB::transaction(function () use ($batchReference, $actor, $requestKey, $reason): ReferenceDataActiveSnapshot {
            SecurityChangeFence::acquire();

            /** @var object{id:string,dataset:string,version:int|string,batch_digest:string,batch_snapshot:string,state:string}|null $staged */
            $staged = DB::table(self::BATCHES)->where('id', $batchReference->value)->lockForUpdate()->first();
            if ($staged === null || $staged->state !== 'staged') {
                throw new InvalidArgumentException('Reference-data staged batch is unavailable.');
            }
            $batch = self::verifiedBatch($staged);
            // The active pointer may not exist on a dataset's first activation,
            // so row locking alone cannot serialize concurrent initial writers.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                'platform-reference-data-activation:'.$batch->dataset,
            ]);
            $current = DB::table(self::ACTIVE)->where('dataset', $batch->dataset)->lockForUpdate()->first();
            $currentVersion = $current === null ? null : (int) $current->version;
            $fingerprint = self::requestFingerprint($batch, $actor, $reason);

            $this->authority->verify('platform_reference_data.activate_snapshot', $actor,
                ['dataset' => $batch->dataset, 'version' => $currentVersion,
                    'activation_reference' => $current?->activation_reference],
                ['dataset' => $batch->dataset, 'version' => $batch->version,
                    'batch_reference' => $batchReference->value, 'batch_digest' => $batch->canonicalDigest(),
                    'request_key' => $requestKey->value], $reason);

            /** @var object{id:string,dataset:string,version:int|string,batch_reference:string,previous_version:int|string|null,request_key:string,request_fingerprint:string,actor_reference:string,reason:string,activated_at:string}|null $replay */
            $replay = DB::table(self::ACTIVATIONS)->where('request_key', $requestKey->value)->lockForUpdate()->first();
            if ($replay !== null) {
                if ($replay->request_fingerprint !== $fingerprint || $replay->batch_reference !== $batchReference->value
                    || $replay->actor_reference !== $actor->value || $replay->reason !== $reason) {
                    throw new InvalidArgumentException('Reference-data activation request key is already bound.');
                }

                return self::snapshotFromActivation($replay, $batch);
            }

            if (DB::table(self::ACTIVATIONS)->where('dataset', $batch->dataset)->where('version', $batch->version)->exists()) {
                throw new InvalidArgumentException('Reference-data version was already activated.');
            }
            if ($currentVersion !== null && $batch->version <= $currentVersion) {
                throw new InvalidArgumentException('Reference-data activation version is stale.');
            }

            $activationId = CanonicalIdentifier::generate();
            $activatedAt = CarbonImmutable::now('UTC');
            DB::table(self::ACTIVATIONS)->insert([
                'id' => $activationId->value,
                'dataset' => $batch->dataset,
                'version' => $batch->version,
                'batch_reference' => $batchReference->value,
                'previous_version' => $currentVersion,
                'request_key' => $requestKey->value,
                'request_fingerprint' => $fingerprint,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'activated_at' => $activatedAt,
            ]);
            DB::table(self::ACTIVE)->updateOrInsert(['dataset' => $batch->dataset], [
                'version' => $batch->version,
                'activation_reference' => $activationId->value,
                'activated_at' => $activatedAt,
            ]);

            return new ReferenceDataActiveSnapshot(
                $activationId->value, $batch, $currentVersion, $actor, $requestKey, $reason, $activatedAt,
            );
        }, 3);
    }

    public function current(string $dataset): ?ReferenceDataActiveSnapshot
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $dataset) !== 1) {
            throw new InvalidArgumentException('Reference-data dataset is unavailable.');
        }
        /** @var object{id:string,dataset:string,version:int|string,batch_reference:string,previous_version:int|string|null,request_key:string,request_fingerprint:string,actor_reference:string,reason:string,activated_at:string,batch_digest:string,batch_snapshot:string}|null $row */
        $row = DB::table(self::ACTIVE.' as active_pointer')
            ->join(self::ACTIVATIONS.' as activation', 'activation.id', '=', 'active_pointer.activation_reference')
            ->join(self::BATCHES.' as batch', 'batch.id', '=', 'activation.batch_reference')
            ->where('active_pointer.dataset', $dataset)
            ->first([
                'activation.id', 'activation.dataset', 'activation.version', 'activation.batch_reference',
                'activation.previous_version', 'activation.request_key', 'activation.request_fingerprint',
                'activation.actor_reference', 'activation.reason', 'activation.activated_at',
                'batch.batch_digest', 'batch.batch_snapshot',
            ]);
        if ($row === null) {
            return null;
        }

        $batch = self::verifiedBatch($row);
        if ($batch->dataset !== $dataset || $batch->version !== (int) $row->version) {
            throw new InvalidArgumentException('Effective reference-data evidence is inconsistent.');
        }

        return self::snapshotFromActivation($row, $batch);
    }

    private static function verifiedBatch(object $row): ReferenceDataImportBatch
    {
        try {
            $batch = ReferenceDataImportBatch::fromCanonicalJson($row->batch_snapshot);
            if ($batch->dataset !== $row->dataset || $batch->version !== (int) $row->version
                || ! hash_equals($row->batch_digest, $batch->canonicalDigest())) {
                throw new InvalidArgumentException('Reference-data batch digest is unavailable.');
            }
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Reference-data staged evidence is inconsistent.', previous: $exception);
        }

        return $batch;
    }

    private static function snapshotFromActivation(object $row, ReferenceDataImportBatch $batch): ReferenceDataActiveSnapshot
    {
        try {
            return new ReferenceDataActiveSnapshot(
                CanonicalIdentifier::fromString($row->id)->value,
                $batch,
                $row->previous_version === null ? null : (int) $row->previous_version,
                CanonicalIdentifier::fromString($row->actor_reference),
                CanonicalIdentifier::fromString($row->request_key),
                $row->reason,
                CarbonImmutable::parse($row->activated_at)->utc(),
            );
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Effective reference-data evidence is inconsistent.', previous: $exception);
        }
    }

    private static function requestFingerprint(ReferenceDataImportBatch $batch, CanonicalIdentifier $actor, string $reason): string
    {
        return hash('sha256', json_encode([
            'dataset' => $batch->dataset,
            'version' => $batch->version,
            'batch_digest' => $batch->canonicalDigest(),
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private static function assertReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Reference-data activation reason is unavailable.');
        }
    }
}
