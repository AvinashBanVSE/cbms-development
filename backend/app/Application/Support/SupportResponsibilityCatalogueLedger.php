<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Persists append-only, versioned Support desk and queue eligibility facts. */
final readonly class SupportResponsibilityCatalogueLedger
{
    public function defineDesk(
        CanonicalIdentifier $version,
        string $deskReference,
        CanonicalIdentifier $provider,
        int $expectedRevision,
        bool $active,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->validate($deskReference, $expectedRevision, $reason);

        return DB::transaction(function () use ($version, $deskReference, $provider, $expectedRevision, $active, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $this->serialize('support-service-desk:'.$deskReference);
            $replay = DB::table('support_service_desk_versions')->where('id', $version->value)->lockForUpdate()->first();
            if ($replay !== null) {
                if (DatabaseRow::string($replay, 'desk_reference') !== $deskReference
                    || DatabaseRow::string($replay, 'provider_reference') !== $provider->value
                    || DatabaseRow::integer($replay, 'revision') !== $expectedRevision + 1
                    || DatabaseRow::string($replay, 'state') !== ($active ? 'active' : 'retired')
                    || DatabaseRow::string($replay, 'actor_reference') !== $actor->value
                    || DatabaseRow::string($replay, 'reason') !== $reason) {
                    throw new InvalidArgumentException('Support desk version identity conflicts.');
                }

                return $expectedRevision + 1;
            }
            $current = DB::table('support_service_desk_versions')->where('desk_reference', $deskReference)
                ->orderByDesc('revision')->lockForUpdate()->first(['id', 'provider_reference', 'revision', 'state']);
            $revision = $current === null ? 0 : DatabaseRow::integer($current, 'revision');
            if ($revision !== $expectedRevision
                || ($current !== null && DatabaseRow::string($current, 'provider_reference') !== $provider->value)) {
                throw new InvalidArgumentException('Support desk version is stale or provider binding conflicts.');
            }
            $nextRevision = $expectedRevision + 1;
            $state = $active ? 'active' : 'retired';
            $existing = DB::table('support_service_desk_versions')->where('desk_reference', $deskReference)
                ->where('revision', $nextRevision)->lockForUpdate()->first();
            if ($existing !== null) {
                if (DatabaseRow::string($existing, 'id') !== $version->value
                    || DatabaseRow::string($existing, 'provider_reference') !== $provider->value
                    || DatabaseRow::string($existing, 'state') !== $state) {
                    throw new InvalidArgumentException('Support desk version identity conflicts.');
                }

                return $nextRevision;
            }
            if (DB::table('support_service_desk_versions')->where('id', $version->value)->exists()) {
                throw new InvalidArgumentException('Support desk version identity already exists.');
            }
            DB::table('support_service_desk_versions')->insert([
                'id' => $version->value, 'desk_reference' => $deskReference,
                'provider_reference' => $provider->value, 'revision' => $nextRevision,
                'state' => $state, 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now('UTC'),
            ]);

            return $nextRevision;
        }, 3);
    }

    public function defineQueue(
        CanonicalIdentifier $version,
        string $deskReference,
        string $queueReference,
        int $expectedRevision,
        bool $active,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->validate($deskReference, $expectedRevision, $reason);
        $this->validateReference($queueReference);

        return DB::transaction(function () use ($version, $deskReference, $queueReference, $expectedRevision, $active, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $this->serialize('support-service-queue:'.$deskReference.':'.$queueReference);
            $replay = DB::table('support_service_queue_versions')->where('id', $version->value)->lockForUpdate()->first();
            if ($replay !== null) {
                if (DatabaseRow::string($replay, 'desk_reference') !== $deskReference
                    || DatabaseRow::string($replay, 'queue_reference') !== $queueReference
                    || DatabaseRow::integer($replay, 'revision') !== $expectedRevision + 1
                    || DatabaseRow::string($replay, 'state') !== ($active ? 'active' : 'retired')
                    || DatabaseRow::string($replay, 'actor_reference') !== $actor->value
                    || DatabaseRow::string($replay, 'reason') !== $reason) {
                    throw new InvalidArgumentException('Support queue version identity conflicts.');
                }

                return $expectedRevision + 1;
            }
            $storedRevision = DB::table('support_service_queue_versions')
                ->where('desk_reference', $deskReference)->where('queue_reference', $queueReference)
                ->max('revision');
            $revision = $storedRevision === null ? 0 : DatabaseRow::integerValue($storedRevision, 'Support queue revision');
            if ($revision !== $expectedRevision) {
                throw new InvalidArgumentException('Support queue version is stale.');
            }
            $nextRevision = $expectedRevision + 1;
            $state = $active ? 'active' : 'retired';
            $existing = DB::table('support_service_queue_versions')->where('desk_reference', $deskReference)
                ->where('queue_reference', $queueReference)->where('revision', $nextRevision)
                ->lockForUpdate()->first();
            if ($existing !== null) {
                if (DatabaseRow::string($existing, 'id') !== $version->value
                    || DatabaseRow::string($existing, 'state') !== $state) {
                    throw new InvalidArgumentException('Support queue version identity conflicts.');
                }

                return $nextRevision;
            }
            if (DB::table('support_service_queue_versions')->where('id', $version->value)->exists()) {
                throw new InvalidArgumentException('Support queue version identity already exists.');
            }
            DB::table('support_service_queue_versions')->insert([
                'id' => $version->value, 'desk_reference' => $deskReference,
                'queue_reference' => $queueReference, 'revision' => $nextRevision,
                'state' => $state, 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now('UTC'),
            ]);

            return $nextRevision;
        }, 3);
    }

    private function validate(string $reference, int $expectedRevision, string $reason): void
    {
        $this->validateReference($reference);
        if ($expectedRevision < 0 || $expectedRevision >= PHP_INT_MAX
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Support responsibility catalogue request is unavailable.');
        }
    }

    private function validateReference(string $reference): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
            throw new InvalidArgumentException('Support responsibility catalogue reference is unavailable.');
        }
    }

    private function serialize(string $identity): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$identity]);
    }
}
