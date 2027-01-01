<?php

declare(strict_types=1);

namespace App\Application\BusinessRelationships;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessState;
use App\Domain\BusinessRelationships\BusinessMappingAction;
use App\Domain\BusinessRelationships\BusinessMappingActor;
use App\Domain\BusinessRelationships\BusinessMappingEndpoint;
use App\Domain\BusinessRelationships\BusinessMappingLifecyclePolicy;
use App\Domain\BusinessRelationships\BusinessMappingPair;
use App\Domain\BusinessRelationships\BusinessMappingRecord;
use App\Domain\BusinessRelationships\BusinessMappingState;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Bounded internal expiry of Pending mapping requests at their immutable deadline. */
final readonly class PendingBusinessMappingExpiry
{
    private const SYSTEM_ACTOR = 'system:business-mapping-expiry';

    private const MAX_BATCH = 250;

    public function __construct(private BusinessMappingWriter $writer = new BusinessMappingWriter) {}

    public function expireDue(int $limit = 100): int
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) {
            throw new InvalidArgumentException('Mapping expiry batch size is unavailable.');
        }

        return DB::transaction(function () use ($limit): int {
            SecurityChangeFence::acquire();
            $now = $this->databaseNow();
            $candidates = DB::table('business_mappings')->where('state', BusinessMappingState::Pending->value)
                ->where('expires_at', '<=', $now)
                ->orderBy('distributor_id')->orderBy('shop_id')->orderBy('id')
                ->limit($limit)->get(['id', 'distributor_id', 'shop_id']);
            $expired = 0;

            foreach ($candidates as $candidate) {
                $mappingId = CanonicalIdentifier::fromString($this->string($candidate, 'id'));
                $distributorId = CanonicalIdentifier::fromString($this->string($candidate, 'distributor_id'));
                $shopId = CanonicalIdentifier::fromString($this->string($candidate, 'shop_id'));
                $endpointIds = [$distributorId->value, $shopId->value];
                sort($endpointIds, SORT_STRING);
                $endpointRows = DB::table('business_entities')->whereIn('id', $endpointIds)
                    ->orderBy('id')->lockForUpdate()->get(['id', 'kind', 'state', 'version']);
                if ($endpointRows->count() !== 2) {
                    throw new InvalidArgumentException('Mapping expiry endpoint binding is unavailable.');
                }
                $endpoints = [];
                foreach ($endpointRows as $row) {
                    $id = CanonicalIdentifier::fromString($this->string($row, 'id'));
                    $kind = BusinessKind::tryFrom($this->string($row, 'kind'));
                    $state = BusinessState::tryFrom($this->string($row, 'state'));
                    if ($kind === null || $state === null) {
                        throw new InvalidArgumentException('Mapping expiry endpoint state is unavailable.');
                    }
                    $endpoints[$id->value] = new BusinessMappingEndpoint(
                        $id,
                        $kind,
                        $state,
                        false,
                        $this->integer($row, 'version'),
                    );
                }

                /** @var stdClass|null $row */
                $row = DB::table('business_mappings')->where('id', $mappingId->value)
                    ->where('state', BusinessMappingState::Pending->value)->where('expires_at', '<=', $now)
                    ->lockForUpdate()->first();
                if ($row === null) {
                    continue;
                }

                $distributor = $endpoints[$distributorId->value] ?? null;
                $shop = $endpoints[$shopId->value] ?? null;
                if (! $distributor instanceof BusinessMappingEndpoint || ! $shop instanceof BusinessMappingEndpoint) {
                    throw new InvalidArgumentException('Mapping expiry endpoint binding is unavailable.');
                }
                $pair = BusinessMappingPair::from($distributor->id, $distributor->kind, $shop->id, $shop->kind);
                $initiator = CanonicalIdentifier::fromString($this->string($row, 'initiator_id'));
                $recipient = CanonicalIdentifier::fromString($this->string($row, 'recipient_id'));
                $expiresAt = new DateTimeImmutable($this->string($row, 'expires_at'));
                $record = new BusinessMappingRecord(
                    $mappingId,
                    $pair,
                    $initiator,
                    $recipient,
                    BusinessMappingState::Pending,
                    $expiresAt,
                    $this->integer($row, 'version'),
                    CanonicalIdentifier::fromString($this->string($row, 'lifecycle_operation_id')),
                    $this->nullableIdentifier($row, 'parent_causation_operation_id'),
                );
                $actor = BusinessMappingActor::system(self::SYSTEM_ACTOR);
                $plan = BusinessMappingLifecyclePolicy::decide(
                    $record,
                    BusinessMappingAction::Expire,
                    $actor,
                    $distributor,
                    $shop,
                    $now,
                    CanonicalIdentifier::generate(),
                    'Pending mapping request reached its fixed expiry.',
                );
                $this->writer->transition($plan);
                $expired++;
            }

            return $expired;
        }, 3);
    }

    private function databaseNow(): DateTimeImmutable
    {
        $row = DB::selectOne('SELECT clock_timestamp() AS instant');
        if (! $row instanceof stdClass || ! is_string($row->instant ?? null)) {
            throw new InvalidArgumentException('Mapping expiry clock is unavailable.');
        }

        return new DateTimeImmutable($row->instant);
    }

    private function string(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Mapping expiry row is invalid.');
        }

        return $value;
    }

    private function integer(stdClass $row, string $column): int
    {
        $value = $row->{$column} ?? null;
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            throw new InvalidArgumentException('Mapping expiry row is invalid.');
        }

        return (int) $value;
    }

    private function nullableIdentifier(stdClass $row, string $column): ?CanonicalIdentifier
    {
        $value = $row->{$column} ?? null;

        return $value === null ? null : (is_string($value) && $value !== ''
            ? CanonicalIdentifier::fromString($value)
            : throw new InvalidArgumentException('Mapping expiry row is invalid.'));
    }
}
