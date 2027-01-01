<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Records an immutable expected-versus-actual payout reconciliation per obligation. */
final readonly class CommercialSettlementReconciliationStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function reconcileObligation(
        CommercialSettlementReconciliationDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $obligation = DB::table('commercial_settlement_obligations')
                ->where('context_reference', $definition->contextReference)
                ->where('obligation_reference', $definition->obligationReference)
                ->lockForUpdate()->first();
            if ($obligation === null) {
                throw new InvalidArgumentException('Commercial settlement obligation is unavailable.');
            }
            $obligationId = $this->stringValue($this->rowValue($obligation, 'id'), 'Settlement obligation identity');
            $beneficiary = $this->stringValue($this->rowValue($obligation, 'beneficiary_reference'),
                'Settlement beneficiary');
            $currency = $this->stringValue($this->rowValue($obligation, 'currency'), 'Settlement currency');
            $expected = $this->integerValue($this->rowValue($obligation, 'amount_minor'), 'Settlement amount');

            // Lock payout states while the obligation lock prevents new allocations.
            // This keeps the report's state and allocation view stable through commit.
            $allocations = DB::table('commercial_payout_allocations as allocations')
                ->join('commercial_payouts as payouts', 'payouts.id', '=', 'allocations.payout_id')
                ->where('allocations.obligation_id', $obligationId)
                ->orderBy('payouts.id')->sharedLock()
                ->get(['allocations.id as allocation_id', 'allocations.payout_id', 'allocations.amount_minor as allocated_minor',
                    'allocations.currency as allocation_currency', 'payouts.context_reference',
                    'payouts.beneficiary_reference', 'payouts.amount_minor as payout_minor', 'payouts.currency as payout_currency',
                    'payouts.state', 'payouts.revision', 'payouts.outcome_provider_reference',
                    'payouts.outcome_evidence_reference']);
            $payoutIds = $allocations->pluck('payout_id')->unique()->values()->all();
            $payoutHistory = $payoutIds === [] ? [] : DB::table('commercial_payout_history')
                ->whereIn('payout_id', $payoutIds)->orderBy('payout_id')->orderBy('revision')
                ->get(['payout_id', 'revision', 'state', 'snapshot'])->all();
            $historyByPayout = [];
            foreach ($payoutHistory as $history) {
                $historyByPayout[$this->stringValue($this->rowValue($history, 'payout_id'), 'Payout history identity')][] = $history;
            }
            $payoutAllocations = $payoutIds === [] ? [] : DB::table('commercial_payout_allocations as allocations')
                ->join('commercial_settlement_obligations as obligations', 'obligations.id', '=', 'allocations.obligation_id')
                ->whereIn('allocations.payout_id', $payoutIds)->orderBy('allocations.payout_id')
                ->orderBy('allocations.obligation_id')
                ->get(['allocations.id', 'allocations.payout_id', 'allocations.obligation_id',
                    'allocations.amount_minor', 'allocations.currency', 'obligations.context_reference',
                    'obligations.beneficiary_reference', 'obligations.currency as obligation_currency'])->all();

            $payoutTotals = [];
            $exceptions = [];
            foreach ($payoutAllocations as $allocation) {
                $payoutId = $this->stringValue($this->rowValue($allocation, 'payout_id'), 'Payout identity');
                $amount = $this->integerValue($this->rowValue($allocation, 'amount_minor'), 'Payout allocation amount');
                $payoutTotals[$payoutId] = $this->safeAdd($payoutTotals[$payoutId] ?? 0, $amount);
                if ($this->rowValue($allocation, 'context_reference') !== $definition->contextReference
                    || $this->rowValue($allocation, 'beneficiary_reference') !== $beneficiary
                    || $this->rowValue($allocation, 'currency') !== $currency
                    || $this->rowValue($allocation, 'obligation_currency') !== $currency) {
                    $exceptions[] = ['kind' => 'payout_allocation_context_mismatch', 'payout_id' => $payoutId,
                        'allocation_id' => $this->stringValue($this->rowValue($allocation, 'id'),
                            'Payout allocation identity')];
                }
            }

            $reserved = 0;
            $settled = 0;
            $unresolved = [];
            $observations = [];
            foreach ($allocations as $allocation) {
                $payoutId = $this->stringValue($this->rowValue($allocation, 'payout_id'), 'Payout identity');
                $amount = $this->integerValue($this->rowValue($allocation, 'allocated_minor'),
                    'Payout allocation amount');
                $state = $this->stringValue($this->rowValue($allocation, 'state'), 'Payout state');
                if ($this->rowValue($allocation, 'context_reference') !== $definition->contextReference
                    || $this->rowValue($allocation, 'beneficiary_reference') !== $beneficiary
                    || $this->rowValue($allocation, 'allocation_currency') !== $currency
                    || $this->rowValue($allocation, 'payout_currency') !== $currency) {
                    $exceptions[] = ['kind' => 'payout_context_mismatch', 'payout_id' => $payoutId];
                }
                if (($payoutTotals[$payoutId] ?? null) !== $this->integerValue(
                    $this->rowValue($allocation, 'payout_minor'), 'Payout amount')) {
                    $exceptions[] = ['kind' => 'payout_allocation_total_mismatch', 'payout_id' => $payoutId];
                }
                if (! $this->payoutHistoryMatches($allocation, $historyByPayout[$payoutId] ?? [])) {
                    $exceptions[] = ['kind' => 'payout_history_mismatch', 'payout_id' => $payoutId];
                    $unresolved[] = ['kind' => 'payout_history_unavailable', 'payout_id' => $payoutId,
                        'state' => $state, 'amount_minor' => $amount];

                    continue;
                }
                if ($state === CommercialPayoutState::Pending->value || $state === CommercialPayoutState::Processing->value) {
                    $reserved = $this->safeAdd($reserved, $amount);
                    $unresolved[] = ['payout_id' => $payoutId, 'state' => $state, 'amount_minor' => $amount];
                } elseif ($state === CommercialPayoutState::Successful->value) {
                    $settled = $this->safeAdd($settled, $amount);
                    $observations[] = ['payout_id' => $payoutId, 'state' => $state, 'amount_minor' => $amount];
                } elseif (in_array($state, [CommercialPayoutState::Failed->value, CommercialPayoutState::Cancelled->value], true)) {
                    $observations[] = ['payout_id' => $payoutId, 'state' => $state, 'amount_minor' => $amount];
                } else {
                    $exceptions[] = ['kind' => 'unknown_payout_state', 'payout_id' => $payoutId];
                }
            }
            if ($reserved > $expected || $settled > $expected || $reserved > $expected - min($settled, $expected)) {
                $exceptions[] = ['kind' => 'obligation_over_allocated', 'reserved_minor' => $reserved,
                    'settled_minor' => $settled, 'obligation_minor' => $expected];
            }
            $outstanding = max(0, $expected - min($settled, $expected));
            $outcome = $exceptions !== [] ? CommercialReconciliationOutcome::Exception
                : ($unresolved !== [] ? CommercialReconciliationOutcome::Uncertain : CommercialReconciliationOutcome::Matched);
            $report = [
                'context_reference' => $definition->contextReference,
                'obligation_id' => $obligationId,
                'obligation_reference' => $definition->obligationReference,
                'beneficiary_reference' => $beneficiary,
                'currency' => $currency,
                'expected_minor' => $expected,
                'reserved_minor' => $reserved,
                'settled_minor' => $settled,
                'outstanding_minor' => $outstanding,
                'outcome' => $outcome->value,
                'exceptions' => $exceptions,
                'unresolved' => $unresolved,
                'observations' => $observations,
            ];
            $sourceFingerprint = hash('sha256', $this->encode([
                'obligation' => ['id' => $obligationId, 'context_reference' => $definition->contextReference,
                    'obligation_reference' => $definition->obligationReference, 'amount_minor' => $expected,
                    'currency' => $currency, 'beneficiary_reference' => $beneficiary],
                'payouts' => array_map(fn (object $allocation): array => [
                    'payout_id' => $this->rowValue($allocation, 'payout_id'),
                    'context_reference' => $this->rowValue($allocation, 'context_reference'),
                    'beneficiary_reference' => $this->rowValue($allocation, 'beneficiary_reference'),
                    'state' => $this->rowValue($allocation, 'state'),
                    'revision' => $this->rowValue($allocation, 'revision'),
                    'outcome_provider_reference' => $this->rowValue($allocation, 'outcome_provider_reference'),
                    'outcome_evidence_reference' => $this->rowValue($allocation, 'outcome_evidence_reference'),
                    'payout_minor' => $this->rowValue($allocation, 'payout_minor'),
                    'payout_currency' => $this->rowValue($allocation, 'payout_currency'),
                    'allocated_minor' => $this->rowValue($allocation, 'allocated_minor'),
                    'allocation_currency' => $this->rowValue($allocation, 'allocation_currency'),
                    'allocation_id' => $this->rowValue($allocation, 'allocation_id'),
                ], $allocations->all()),
                'payout_history' => array_map(fn (object $history): array => [
                    'payout_id' => $this->rowValue($history, 'payout_id'),
                    'revision' => $this->rowValue($history, 'revision'),
                    'state' => $this->rowValue($history, 'state'),
                    'snapshot' => $this->rowValue($history, 'snapshot'),
                ], $payoutHistory),
                'payout_allocations' => array_map(fn (object $allocation): array => [
                    'id' => $this->rowValue($allocation, 'id'),
                    'payout_id' => $this->rowValue($allocation, 'payout_id'),
                    'obligation_id' => $this->rowValue($allocation, 'obligation_id'),
                    'amount_minor' => $this->rowValue($allocation, 'amount_minor'),
                    'currency' => $this->rowValue($allocation, 'currency'),
                    'context_reference' => $this->rowValue($allocation, 'context_reference'),
                    'beneficiary_reference' => $this->rowValue($allocation, 'beneficiary_reference'),
                    'obligation_currency' => $this->rowValue($allocation, 'obligation_currency'),
                ], $payoutAllocations),
            ]));
            $report['source_fingerprint'] = $sourceFingerprint;

            $this->lock('commercial-settlement-reconciliation:'.$definition->contextReference.':'
                .$definition->reconciliationReference);
            $existing = DB::table('commercial_settlement_reconciliations')
                ->where('context_reference', $definition->contextReference)
                ->where('reconciliation_reference', $definition->reconciliationReference)->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'obligation_id'), 'Reconciliation obligation')
                        !== $obligationId
                    || $this->stringValue($this->rowValue($existing, 'source_fingerprint'), 'Reconciliation source')
                        !== $sourceFingerprint) {
                    throw new InvalidArgumentException('Commercial settlement reconciliation reference conflicts.');
                }
                $id = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Settlement reconciliation identity'));
                $report['reconciliation_id'] = $id->value;
                $this->authority->verify('commercial_settlement_reconciliations.create', $actor, [], $report, $reason);

                return $id;
            }
            $id = CanonicalIdentifier::generate();
            $report['reconciliation_id'] = $id->value;
            $this->authority->verify('commercial_settlement_reconciliations.create', $actor, [], $report, $reason);
            DB::table('commercial_settlement_reconciliations')->insert([
                'id' => $id->value, 'context_reference' => $definition->contextReference,
                'obligation_id' => $obligationId, 'reconciliation_reference' => $definition->reconciliationReference,
                'outcome' => $outcome->value, 'source_fingerprint' => $sourceFingerprint,
                'report' => $this->encode($report), 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now(),
            ]);
            DB::table('commercial_settlement_reconciliation_history')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'reconciliation_id' => $id->value,
                'outcome' => $outcome->value, 'source_fingerprint' => $sourceFingerprint,
                'report' => $this->encode($report), 'actor_reference' => $actor->value,
                'reason' => $reason, 'recorded_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    /** @return array<string,mixed> */
    public function report(CanonicalIdentifier $reconciliation): array
    {
        $row = DB::table('commercial_settlement_reconciliations')->where('id', $reconciliation->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial settlement reconciliation is unavailable.');
        }
        $encoded = $this->stringValue($this->rowValue($row, 'report'), 'Settlement reconciliation report');
        try {
            $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial settlement reconciliation report is unavailable.',
                previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Commercial settlement reconciliation report is unavailable.');
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial settlement reconciliation report is unavailable.');
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Settlement reconciliation evidence is unavailable.', previous: $exception);
        }
    }

    private function lock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial settlement reconciliation reason is unavailable.');
        }
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value, string $label = 'Settlement amount'): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $validated = filter_var($value, FILTER_VALIDATE_INT);
            if ($validated !== false && $validated >= 0) {
                return $validated;
            }
        }

        throw new InvalidArgumentException($label.' is unavailable.');
    }

    private function safeAdd(int $left, int $right): int
    {
        if ($right > PHP_INT_MAX - $left) {
            throw new InvalidArgumentException('Commercial settlement reconciliation amount exceeds supported precision.');
        }

        return $left + $right;
    }

    /** @param list<object> $history */
    private function payoutHistoryMatches(object $payout, array $history): bool
    {
        $payoutId = $this->stringValue($this->rowValue($payout, 'payout_id'), 'Payout identity');
        $currentRevision = $this->integerValue($this->rowValue($payout, 'revision'), 'Payout revision');
        $currentState = $this->stringValue($this->rowValue($payout, 'state'), 'Payout state');
        if ($currentRevision < 1 || count($history) !== $currentRevision) {
            return false;
        }

        $previousState = null;
        foreach ($history as $index => $entry) {
            $revision = $this->integerValue($this->rowValue($entry, 'revision'), 'Payout history revision');
            $state = $this->stringValue($this->rowValue($entry, 'state'), 'Payout history state');
            $encoded = $this->rowValue($entry, 'snapshot');
            if ($revision !== $index + 1 || ! is_string($encoded)) {
                return false;
            }
            try {
                $snapshot = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return false;
            }
            if (! is_array($snapshot) || array_is_list($snapshot) || ($snapshot['payout_id'] ?? null) !== $payoutId) {
                return false;
            }
            if ($revision === 1) {
                if ($state !== CommercialPayoutState::Pending->value
                    || ($snapshot['state'] ?? null) !== CommercialPayoutState::Pending->value) {
                    return false;
                }
            } else {
                if (($snapshot['revision'] ?? null) !== $revision) {
                    return false;
                }
                if ($previousState === CommercialPayoutState::Pending->value) {
                    $validTransition = in_array($state, [CommercialPayoutState::Processing->value,
                        CommercialPayoutState::Successful->value, CommercialPayoutState::Failed->value,
                        CommercialPayoutState::Cancelled->value], true);
                } else {
                    $validTransition = $previousState === CommercialPayoutState::Processing->value
                        && in_array($state, [CommercialPayoutState::Successful->value,
                            CommercialPayoutState::Failed->value], true);
                }
                if (! $validTransition) {
                    return false;
                }
                if (in_array($state, [CommercialPayoutState::Successful->value, CommercialPayoutState::Failed->value], true)) {
                    if (($snapshot['outcome'] ?? null) !== $state
                        || ($snapshot['provider_reference'] ?? null)
                            !== $this->rowValue($payout, 'outcome_provider_reference')
                        || ($snapshot['evidence_reference'] ?? null)
                            !== $this->rowValue($payout, 'outcome_evidence_reference')) {
                        return false;
                    }
                } elseif (($snapshot['from_state'] ?? null) !== $previousState
                    || ($snapshot['to_state'] ?? null) !== $state) {
                    return false;
                }
            }
            $previousState = $state;
        }

        return $previousState === $currentState;
    }
}
