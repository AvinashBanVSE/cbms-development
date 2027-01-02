<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Persists the bounded commercial double-entry foundation. Source events,
 * financial calculation and external settlement remain separate contracts.
 */
final readonly class CommercialLedgerStore
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CommercialLedgerPostingContractVerifier $postingContracts = new FailClosedCommercialLedgerPostingContractVerifier,
        private CommercialLedgerPeriodGovernanceEvidenceVerifier $periodGovernance = new DatabaseCommercialLedgerPeriodGovernanceEvidenceVerifier,
    ) {}

    public function registerAccount(
        string $contextReference,
        string $accountReference,
        string $currencyCode,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->reference($contextReference, 'Commercial ledger context');
        $this->reference($accountReference, 'Commercial ledger account');
        $this->currencyCode($currencyCode);
        $this->requireReason($reason);

        return DB::transaction(function () use ($contextReference, $accountReference, $currencyCode, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->lock('commercial-ledger-account:'.$accountReference);
            $existing = DB::table('commercial_ledger_accounts')->where('stable_reference', $accountReference)
                ->lockForUpdate()->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'context_reference'), 'Commercial ledger context')
                    !== $contextReference) {
                    throw new InvalidArgumentException('Commercial ledger account context conflicts.');
                }
                $existingId = $this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial ledger account identity');
                $existingCurrency = $this->rowValue($existing, 'currency_code');
                if ($existingCurrency === null) {
                    $used = DB::table('commercial_ledger_entries as entries')
                        ->join('commercial_ledger_journals as journals', 'journals.id', '=', 'entries.journal_id')
                        ->where('journals.context_reference', $contextReference)
                        ->where('entries.account_reference', $accountReference)->exists();
                    if ($used) {
                        throw new InvalidArgumentException('Commercial ledger account currency cannot be assigned after posting.');
                    }
                    $this->authority->verify('commercial_ledger_accounts.register', $actor, [
                        'account_id' => $existingId,
                        'context_reference' => $contextReference,
                        'account_reference' => $accountReference,
                        'currency_code' => null,
                    ], [
                        'account_id' => $existingId,
                        'context_reference' => $contextReference,
                        'account_reference' => $accountReference,
                        'currency_code' => $currencyCode,
                    ], $reason);
                    DB::table('commercial_ledger_accounts')->where('id', $existingId)->update([
                        'currency_code' => $currencyCode,
                        'actor_reference' => $actor->value,
                        'reason' => $reason,
                        'updated_at' => now(),
                    ]);

                    return CanonicalIdentifier::fromString($existingId);
                }
                if (! is_string($existingCurrency) || $existingCurrency !== $currencyCode) {
                    throw new InvalidArgumentException('Commercial ledger account context conflicts.');
                }
                $this->authority->verify('commercial_ledger_accounts.register', $actor, [], [
                    'account_id' => $existingId,
                    'context_reference' => $contextReference,
                    'account_reference' => $accountReference,
                    'currency_code' => $currencyCode,
                ], $reason);

                return CanonicalIdentifier::fromString($existingId);
            }
            $id = CanonicalIdentifier::generate();
            $after = ['account_id' => $id->value, 'context_reference' => $contextReference,
                'account_reference' => $accountReference, 'currency_code' => $currencyCode];
            $this->authority->verify('commercial_ledger_accounts.register', $actor, [], $after, $reason);
            DB::table('commercial_ledger_accounts')->insert([
                'id' => $id->value, 'context_reference' => $contextReference,
                'stable_reference' => $accountReference, 'currency_code' => $currencyCode,
                'actor_reference' => $actor->value,
                'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    public function openPeriod(
        string $contextReference,
        string $periodReference,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->reference($contextReference, 'Commercial ledger context');
        $this->reference($periodReference, 'Commercial ledger period');
        $this->requireReason($reason);
        if ($endsAt <= $startsAt) {
            throw new InvalidArgumentException('Commercial ledger period interval is unavailable.');
        }

        return DB::transaction(function () use ($contextReference, $periodReference, $startsAt, $endsAt,
            $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->lockPeriodContext($contextReference);
            $existing = DB::table('commercial_ledger_periods')
                ->where('context_reference', $contextReference)->where('stable_reference', $periodReference)->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'state'), 'Commercial ledger period state') !== 'open'
                    || $this->periodBoundary($existing, 'starts_at') != $startsAt
                    || $this->periodBoundary($existing, 'ends_at') != $endsAt) {
                    throw new InvalidArgumentException('Commercial ledger period conflicts.');
                }
                $existingId = $this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial ledger period identity');
                $this->authority->verify('commercial_ledger_periods.open', $actor, [], [
                    'period_id' => $existingId,
                    'context_reference' => $contextReference,
                    'period_reference' => $periodReference,
                    'state' => 'open',
                    'starts_at' => CommercialInstant::encode($startsAt),
                    'ends_at' => CommercialInstant::encode($endsAt),
                ], $reason);

                return CanonicalIdentifier::fromString($existingId);
            }
            $overlap = DB::table('commercial_ledger_periods')->where('context_reference', $contextReference)
                ->where('state', 'open')->where('starts_at', '<', CommercialInstant::encode($endsAt))
                ->where('ends_at', '>', CommercialInstant::encode($startsAt))->exists();
            if ($overlap) {
                throw new InvalidArgumentException('Commercial ledger period overlaps an open period.');
            }
            $id = CanonicalIdentifier::generate();
            $after = ['period_id' => $id->value, 'context_reference' => $contextReference,
                'period_reference' => $periodReference, 'state' => 'open',
                'starts_at' => CommercialInstant::encode($startsAt), 'ends_at' => CommercialInstant::encode($endsAt)];
            $this->authority->verify('commercial_ledger_periods.open', $actor, [], $after, $reason);
            DB::table('commercial_ledger_periods')->insert([
                'id' => $id->value, 'context_reference' => $contextReference,
                'stable_reference' => $periodReference, 'starts_at' => CommercialInstant::encode($startsAt),
                'ends_at' => CommercialInstant::encode($endsAt), 'state' => 'open', 'actor_reference' => $actor->value,
                'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->periodHistory($id->value, null, 'open', 'opened', $actor, $reason, $after);

            return $id;
        }, 3);
    }

    public function post(
        CommercialLedgerPostingDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        $execution = app(ExecutionTransaction::class);
        $journal = $execution->execute(
            'commercial',
            'commercial.ledger.post',
            'ledger:'.hash('sha256', $definition->contextReference),
            $definition->idempotencyKey,
            hash('sha256', $this->encode($this->canonical($definition->toArray()))),
            $actor->value,
            function (string $attempt) use ($definition, $actor, $reason, $execution): string {
                [$journal, $postedNow] = $this->postJournal($definition, $actor, $reason);
                if ($postedNow) {
                    $execution->recordEvent($attempt, CommercialEventContracts::LEDGER_JOURNAL_POSTED,
                        'commercial', [
                            'journal_id' => $journal->value,
                            'source_event_reference' => $definition->sourceEventReference,
                        ]);
                }

                return $journal->value;
            },
            onCommittedReplay: function () use ($definition, $actor, $reason): void {
                $this->assertPostedReplay($definition, $actor, $reason);
            },
        );

        return CanonicalIdentifier::fromString($journal);
    }

    /** @return array{CanonicalIdentifier,bool} */
    private function postJournal(
        CommercialLedgerPostingDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        return DB::transaction(function () use ($definition, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $this->lock('commercial-ledger-posting:'.$definition->contextReference.':'.$definition->idempotencyKey);
            // Source-event identity is independent of the caller's idempotency key.
            // Serialize that boundary too so a concurrent retry with another key is
            // rejected by the domain check instead of racing into the unique index.
            $this->lock('commercial-ledger-source-event:'.$definition->contextReference.':'.$definition->sourceEventReference);
            $existing = DB::table('commercial_ledger_journals')
                ->where('context_reference', $definition->contextReference)
                ->where('idempotency_key', $definition->idempotencyKey)->lockForUpdate()->first();
            $journal = null;
            if ($existing !== null) {
                $existingSnapshot = $this->decode($this->stringValue($this->rowValue($existing, 'snapshot'),
                    'Commercial ledger snapshot'));
                if ($this->canonical($existingSnapshot) !== $this->canonical($definition->toArray())) {
                    throw new InvalidArgumentException('Commercial ledger idempotency key conflicts.');
                }

                $journal = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial ledger journal identity'));
                $state = $this->stringValue($this->rowValue($existing, 'state'), 'Commercial ledger journal state');
                if ($state === 'posted') {
                    $this->authority->verify('commercial_ledger_journals.post', $actor, [], [
                        'journal_id' => $journal->value, 'state' => 'posted',
                        'snapshot' => $definition->toArray(), 'replay' => true,
                    ], $reason);

                    return [$journal, false];
                }
                if ($state !== 'draft') {
                    throw new InvalidArgumentException('Commercial ledger journal is terminal and cannot be posted.');
                }
            }
            $this->postingContracts->verifyOriginal($definition);
            $this->assertLedgerContext($definition, true);
            $sourceEvent = DB::table('commercial_ledger_journals')->where('context_reference', $definition->contextReference)
                ->where('source_event_reference', $definition->sourceEventReference)->whereNull('linked_journal_id');
            if ($journal !== null) {
                $sourceEvent->where('id', '<>', $journal->value);
            }
            if ($sourceEvent->exists()) {
                throw new InvalidArgumentException('Commercial ledger source event is already posted.');
            }
            $id = $journal ?? CanonicalIdentifier::generate();
            $after = ['journal_id' => $id->value, 'state' => 'posted', 'snapshot' => $definition->toArray()];
            $this->authority->verify('commercial_ledger_journals.post', $actor, [], $after, $reason);
            if ($existing === null) {
                $this->insertDraft($id, $definition, 'original', null, $definition->toArray(), $actor, $reason);
            }
            $this->finishDraft($id, $definition->toArray(), $actor, $reason);

            return [$id, true];
        }, 3);
    }

    private function assertPostedReplay(
        CommercialLedgerPostingDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        SecurityChangeFence::acquire();
        $this->lock('commercial-ledger-posting:'.$definition->contextReference.':'.$definition->idempotencyKey);
        $existing = DB::table('commercial_ledger_journals')
            ->where('context_reference', $definition->contextReference)
            ->where('idempotency_key', $definition->idempotencyKey)->lockForUpdate()->first();
        if ($existing === null
            || $this->canonical($this->decode($this->stringValue($this->rowValue($existing, 'snapshot'),
                'Commercial ledger snapshot'))) !== $this->canonical($definition->toArray())
            || $this->stringValue($this->rowValue($existing, 'state'), 'Commercial ledger journal state') !== 'posted') {
            throw new InvalidArgumentException('Commercial ledger journal replay is unavailable.');
        }
        $journal = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
            'Commercial ledger journal identity'));
        $this->authority->verify('commercial_ledger_journals.post', $actor, [], [
            'journal_id' => $journal->value, 'state' => 'posted',
            'snapshot' => $definition->toArray(), 'replay' => true,
        ], $reason);
    }

    /** Stores a source-linked, balanced unposted journal for later posting or discard. */
    public function createDraft(
        CommercialLedgerPostingDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->lock('commercial-ledger-posting:'.$definition->contextReference.':'.$definition->idempotencyKey);
            $this->lock('commercial-ledger-source-event:'.$definition->contextReference.':'.$definition->sourceEventReference);
            $existing = DB::table('commercial_ledger_journals')
                ->where('context_reference', $definition->contextReference)
                ->where('idempotency_key', $definition->idempotencyKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($this->canonical($this->decode($this->stringValue($this->rowValue($existing, 'snapshot'),
                    'Commercial ledger snapshot'))) !== $this->canonical($definition->toArray())) {
                    throw new InvalidArgumentException('Commercial ledger idempotency key conflicts.');
                }
                if ($this->stringValue($this->rowValue($existing, 'state'), 'Commercial ledger journal state') !== 'draft') {
                    throw new InvalidArgumentException('Commercial ledger journal is no longer a draft.');
                }
                $journal = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial ledger journal identity'));
                $this->authority->verify('commercial_ledger_journals.create_draft', $actor, [], [
                    'journal_id' => $journal->value, 'context_reference' => $definition->contextReference,
                    'source_event_reference' => $definition->sourceEventReference,
                    'idempotency_key' => $definition->idempotencyKey,
                    'state' => 'draft', 'snapshot' => $definition->toArray(),
                    'replay' => true,
                ], $reason);

                return $journal;
            }

            $this->postingContracts->verifyOriginal($definition);
            $this->assertLedgerContext($definition, false);
            if (DB::table('commercial_ledger_journals')->where('context_reference', $definition->contextReference)
                ->where('source_event_reference', $definition->sourceEventReference)
                ->whereNull('linked_journal_id')->exists()) {
                throw new InvalidArgumentException('Commercial ledger source event already has a journal.');
            }
            $journal = CanonicalIdentifier::generate();
            $this->authority->verify('commercial_ledger_journals.create_draft', $actor, [], [
                'journal_id' => $journal->value, 'context_reference' => $definition->contextReference,
                'source_event_reference' => $definition->sourceEventReference,
                'idempotency_key' => $definition->idempotencyKey,
                'state' => 'draft', 'snapshot' => $definition->toArray(),
            ], $reason);
            $this->insertDraft($journal, $definition, 'original', null, $definition->toArray(), $actor, $reason);

            return $journal;
        }, 3);
    }

    /** Performs the only permitted Draft → Discarded transition. */
    public function discardDraft(CanonicalIdentifier $journal, CanonicalIdentifier $actor, string $reason): void
    {
        $this->requireReason($reason);
        DB::transaction(function () use ($journal, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $record = DB::table('commercial_ledger_journals')->where('id', $journal->value)->lockForUpdate()->first();
            if ($record === null) {
                throw new InvalidArgumentException('Commercial ledger journal is unavailable for discard.');
            }
            $state = $this->stringValue($this->rowValue($record, 'state'), 'Commercial ledger journal state');
            $snapshot = $this->decode($this->stringValue($this->rowValue($record, 'snapshot'),
                'Commercial ledger snapshot'));
            if ($state === 'discarded') {
                $history = DB::table('commercial_ledger_history')->where('journal_id', $journal->value)
                    ->where('action', 'discarded')->where('actor_reference', $actor->value)
                    ->where('reason', $reason)->first();
                if ($history === null) {
                    throw new InvalidArgumentException('Commercial ledger journal is terminal and cannot be discarded again.');
                }
                $this->authority->verify('commercial_ledger_journals.discard_draft', $actor, [
                    'journal_id' => $journal->value, 'context_reference' => $this->stringValue(
                        $this->rowValue($record, 'context_reference'), 'Commercial ledger context'), 'state' => 'draft',
                ], ['journal_id' => $journal->value,
                    'context_reference' => $this->stringValue($this->rowValue($record, 'context_reference'),
                        'Commercial ledger context'),
                    'state' => 'discarded', 'snapshot' => $snapshot,
                    'replay' => true], $reason);

                return;
            }
            if ($state !== 'draft') {
                throw new InvalidArgumentException('Only a draft commercial journal can be discarded.');
            }
            $this->authority->verify('commercial_ledger_journals.discard_draft', $actor, [
                'journal_id' => $journal->value, 'context_reference' => $this->stringValue(
                    $this->rowValue($record, 'context_reference'), 'Commercial ledger context'), 'state' => 'draft',
            ], ['journal_id' => $journal->value,
                'context_reference' => $this->stringValue($this->rowValue($record, 'context_reference'),
                    'Commercial ledger context'),
                'state' => 'discarded', 'snapshot' => $snapshot], $reason);
            DB::table('commercial_ledger_history')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'journal_id' => $journal->value,
                'action' => 'discarded', 'actor_reference' => $actor->value, 'reason' => $reason,
                'snapshot' => $this->encode($snapshot), 'recorded_at' => now(),
            ]);
            $this->transitionDraft($journal, 'discarded');
        }, 3);
    }

    public function postCorrection(
        CommercialLedgerCorrectionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        $posting = $definition->posting;
        $execution = app(ExecutionTransaction::class);
        $journal = $execution->execute(
            'commercial',
            'commercial.ledger.post_correction',
            'ledger:'.hash('sha256', $posting->contextReference),
            $posting->idempotencyKey,
            hash('sha256', $this->encode($this->canonical($definition->toArray()))),
            $actor->value,
            function (string $attempt) use ($definition, $actor, $reason, $execution): string {
                [$journal, $postedNow] = $this->postCorrectionJournal($definition, $actor, $reason);
                if ($postedNow) {
                    $execution->recordEvent($attempt, CommercialEventContracts::LEDGER_JOURNAL_POSTED,
                        'commercial', [
                            'journal_id' => $journal->value,
                            'source_event_reference' => $definition->posting->sourceEventReference,
                        ]);
                }

                return $journal->value;
            },
            onCommittedReplay: function () use ($definition, $actor, $reason): void {
                $this->assertPostedCorrectionReplay($definition, $actor, $reason);
            },
        );

        return CanonicalIdentifier::fromString($journal);
    }

    /** @return array{CanonicalIdentifier,bool} */
    private function postCorrectionJournal(
        CommercialLedgerCorrectionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        return DB::transaction(function () use ($definition, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $posting = $definition->posting;
            $this->lock('commercial-ledger-posting:'.$posting->contextReference.':'.$posting->idempotencyKey);
            $this->lock('commercial-ledger-source-event:'.$posting->contextReference.':'.$posting->sourceEventReference);
            $existing = DB::table('commercial_ledger_journals')
                ->where('context_reference', $posting->contextReference)
                ->where('idempotency_key', $posting->idempotencyKey)->lockForUpdate()->first();
            $journal = null;
            if ($existing !== null) {
                if ($this->canonical($this->decode($this->stringValue($this->rowValue($existing, 'snapshot'),
                    'Commercial ledger correction snapshot'))) !== $this->canonical($definition->toArray())) {
                    throw new InvalidArgumentException('Commercial ledger correction idempotency key conflicts.');
                }

                $journal = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial ledger correction identity'));
                $state = $this->stringValue($this->rowValue($existing, 'state'), 'Commercial ledger journal state');
                if ($state === 'posted') {
                    $this->authority->verify('commercial_ledger_journals.post_correction', $actor, [], [
                        'journal_id' => $journal->value, 'journal_kind' => $definition->journalKind,
                        'linked_journal_id' => $definition->originalJournal->value, 'state' => 'posted',
                        'snapshot' => $definition->toArray(), 'replay' => true,
                    ], $reason);

                    return [$journal, false];
                }
                if ($state !== 'draft') {
                    throw new InvalidArgumentException('Commercial ledger correction is terminal and cannot be posted.');
                }
            }
            $this->postingContracts->verifyCorrection($definition);
            $original = DB::table('commercial_ledger_journals')->where('id', $definition->originalJournal->value)
                ->lockForUpdate()->first();
            if ($original === null
                || $this->stringValue($this->rowValue($original, 'context_reference'), 'Commercial ledger context')
                    !== $posting->contextReference
                || $this->stringValue($this->rowValue($original, 'state'), 'Commercial ledger journal state')
                    !== 'posted') {
                throw new InvalidArgumentException('Commercial ledger original journal is unavailable.');
            }
            if ($this->stringValue($this->rowValue($original, 'currency_code'), 'Commercial ledger currency')
                !== $posting->currencyCode) {
                throw new InvalidArgumentException('Commercial ledger correction currency does not match original journal.');
            }
            $this->assertLedgerContext($posting, true, true);
            if ($definition->journalKind === 'reversal') {
                $this->assertReversal($definition);
            }
            $sourceEvent = DB::table('commercial_ledger_journals')->where('context_reference', $posting->contextReference)
                ->where('source_event_reference', $posting->sourceEventReference)
                ->where('linked_journal_id', $definition->originalJournal->value);
            if ($journal !== null) {
                $sourceEvent->where('id', '<>', $journal->value);
            }
            if ($sourceEvent->exists()) {
                throw new InvalidArgumentException('Commercial ledger correction source event is already posted.');
            }
            $id = $journal ?? CanonicalIdentifier::generate();
            $after = ['journal_id' => $id->value, 'journal_kind' => $definition->journalKind,
                'linked_journal_id' => $definition->originalJournal->value, 'state' => 'posted',
                'snapshot' => $definition->toArray()];
            $this->authority->verify('commercial_ledger_journals.post_correction', $actor, [], $after, $reason);
            if ($existing === null) {
                $this->insertDraft($id, $posting, $definition->journalKind, $definition->originalJournal,
                    $definition->toArray(), $actor, $reason);
            }
            $this->finishDraft($id, $definition->toArray(), $actor, $reason);

            return [$id, true];
        }, 3);
    }

    private function assertPostedCorrectionReplay(
        CommercialLedgerCorrectionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $posting = $definition->posting;
        SecurityChangeFence::acquire();
        $this->lock('commercial-ledger-posting:'.$posting->contextReference.':'.$posting->idempotencyKey);
        $existing = DB::table('commercial_ledger_journals')
            ->where('context_reference', $posting->contextReference)
            ->where('idempotency_key', $posting->idempotencyKey)->lockForUpdate()->first();
        if ($existing === null
            || $this->canonical($this->decode($this->stringValue($this->rowValue($existing, 'snapshot'),
                'Commercial ledger correction snapshot'))) !== $this->canonical($definition->toArray())
            || $this->stringValue($this->rowValue($existing, 'state'), 'Commercial ledger journal state') !== 'posted'
            || $this->stringValue($this->rowValue($existing, 'journal_kind'), 'Commercial ledger journal kind')
                !== $definition->journalKind
            || $this->stringValue($this->rowValue($existing, 'linked_journal_id'),
                'Commercial ledger linked journal') !== $definition->originalJournal->value) {
            throw new InvalidArgumentException('Commercial ledger correction replay is unavailable.');
        }
        $journal = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
            'Commercial ledger correction identity'));
        $this->authority->verify('commercial_ledger_journals.post_correction', $actor, [], [
            'journal_id' => $journal->value, 'journal_kind' => $definition->journalKind,
            'linked_journal_id' => $definition->originalJournal->value, 'state' => 'posted',
            'snapshot' => $definition->toArray(), 'replay' => true,
        ], $reason);
    }

    public function closePeriod(
        string $contextReference,
        string $periodReference,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $this->reference($contextReference, 'Commercial ledger context');
        $this->reference($periodReference, 'Commercial ledger period');
        $this->requireReason($reason);
        DB::transaction(function () use ($contextReference, $periodReference, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $this->lockPeriodContext($contextReference);
            $period = DB::table('commercial_ledger_periods')
                ->where('context_reference', $contextReference)->where('stable_reference', $periodReference)
                ->lockForUpdate()->first();
            if ($period === null) {
                throw new InvalidArgumentException('Commercial ledger period is unavailable for closing.');
            }
            $periodId = $this->stringValue($this->rowValue($period, 'id'), 'Commercial ledger period identity');
            $state = $this->stringValue($this->rowValue($period, 'state'), 'Commercial ledger period state');
            if ($state === 'closed'
                && $this->rowValue($period, 'actor_reference') === $actor->value
                && $this->rowValue($period, 'reason') === $reason
                && ($history = DB::table('commercial_ledger_period_history')->where('period_id', $periodId)
                    ->where('from_state', 'open')->where('to_state', 'closed')->where('action', 'closed')
                    ->where('actor_reference', $actor->value)->where('reason', $reason)->first(['snapshot'])) !== null) {
                $snapshot = $this->decode($this->stringValue($this->rowValue($history, 'snapshot'),
                    'Commercial ledger period history snapshot'));
                $validation = $this->evidenceReference($snapshot['financial_validation_evidence_reference'] ?? null,
                    'Commercial financial period validation');
                $this->authority->verify('commercial_ledger_periods.close', $actor,
                    ['period_id' => $periodId, 'state' => 'open'],
                    ['period_id' => $periodId, 'state' => 'closed', 'financial_validation_evidence_reference' => $validation,
                        'replay' => true], $reason);

                return;
            }
            if ($state !== 'open') {
                throw new InvalidArgumentException('Commercial ledger period is unavailable for closing.');
            }
            $validation = $this->evidenceReference($this->periodGovernance->verify(
                $this->periodGovernanceBinding($period, 'close', $actor, $reason),
            ), 'Commercial financial period validation');
            $this->authority->verify('commercial_ledger_periods.close', $actor, [
                'period_id' => $periodId, 'state' => 'open',
            ], [
                'period_id' => $periodId, 'state' => 'closed',
                'financial_validation_evidence_reference' => $validation,
            ], $reason);
            DB::table('commercial_ledger_periods')->where('id', $periodId)->update([
                'state' => 'closed', 'actor_reference' => $actor->value,
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->periodHistory($periodId, 'open', 'closed', 'closed', $actor, $reason, [
                'period_id' => $periodId, 'state' => 'closed',
                'financial_validation_evidence_reference' => $validation,
            ]);
        }, 3);
    }

    public function reopenPeriod(
        string $contextReference,
        string $periodReference,
        CanonicalIdentifier $actor,
        string $reason,
        ?CanonicalIdentifier $approvalRequest = null,
    ): void {
        $this->reference($contextReference, 'Commercial ledger context');
        $this->reference($periodReference, 'Commercial ledger period');
        $this->requireReason($reason);
        DB::transaction(function () use ($contextReference, $periodReference, $actor, $reason, $approvalRequest): void {
            SecurityChangeFence::acquire();
            $this->lockPeriodContext($contextReference);
            $period = DB::table('commercial_ledger_periods')
                ->where('context_reference', $contextReference)->where('stable_reference', $periodReference)
                ->lockForUpdate()->first();
            if ($period === null) {
                throw new InvalidArgumentException('Commercial ledger period is unavailable for reopening.');
            }
            $periodId = $this->stringValue($this->rowValue($period, 'id'), 'Commercial ledger period identity');
            $state = $this->stringValue($this->rowValue($period, 'state'), 'Commercial ledger period state');
            if ($state === 'open'
                && $this->rowValue($period, 'actor_reference') === $actor->value
                && $this->rowValue($period, 'reason') === $reason
                && ($history = DB::table('commercial_ledger_period_history')->where('period_id', $periodId)
                    ->where('from_state', 'closed')->where('to_state', 'open')->where('action', 'reopened')
                    ->where('actor_reference', $actor->value)->where('reason', $reason)->first(['snapshot'])) !== null) {
                $snapshot = $this->decode($this->stringValue($this->rowValue($history, 'snapshot'),
                    'Commercial ledger period history snapshot'));
                $approval = $this->evidenceReference($snapshot['approval_evidence_reference'] ?? null,
                    'Commercial financial period reopening approval');
                $this->assertApprovalReplayBinding($approval, $approvalRequest);
                $this->authority->verify('commercial_ledger_periods.reopen', $actor,
                    ['period_id' => $periodId, 'state' => 'closed'],
                    ['period_id' => $periodId, 'state' => 'open', 'approval_evidence_reference' => $approval,
                        'replay' => true], $reason);

                return;
            }
            if ($state !== 'closed') {
                throw new InvalidArgumentException('Commercial ledger period is unavailable for reopening.');
            }
            if (DB::table('commercial_ledger_periods')->where('context_reference', $contextReference)
                ->where('state', 'open')->where('starts_at', '<', $this->rowValue($period, 'ends_at'))
                ->where('ends_at', '>', $this->rowValue($period, 'starts_at'))->exists()) {
                throw new InvalidArgumentException('Commercial ledger period overlaps an open period.');
            }
            $approval = $this->evidenceReference($this->periodGovernance->verify(
                $this->periodGovernanceBinding($period, 'reopen', $actor, $reason, $approvalRequest),
            ), 'Commercial financial period reopening approval');
            $this->authority->verify('commercial_ledger_periods.reopen', $actor, [
                'period_id' => $periodId, 'state' => 'closed',
            ], [
                'period_id' => $periodId, 'state' => 'open',
                'approval_evidence_reference' => $approval,
            ], $reason);
            DB::table('commercial_ledger_periods')->where('id', $periodId)->update([
                'state' => 'open', 'actor_reference' => $actor->value,
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->periodHistory($periodId, 'closed', 'open', 'reopened', $actor, $reason, [
                'period_id' => $periodId, 'state' => 'open',
                'approval_evidence_reference' => $approval,
            ]);
        }, 3);
    }

    private function assertLedgerContext(
        CommercialLedgerPostingDefinition $posting,
        bool $requireOpenPeriod,
        bool $correction = false,
    ): void {
        $operation = $correction ? 'correction' : 'posting';
        $period = DB::table('commercial_ledger_periods')->where('context_reference', $posting->contextReference)
            ->where('stable_reference', $posting->periodReference)->lockForUpdate()->first();
        if ($period === null || ($requireOpenPeriod
            && $this->stringValue($this->rowValue($period, 'state'), 'Commercial ledger period state') !== 'open')) {
            throw new InvalidArgumentException('Commercial ledger period is unavailable for '.$operation.'.');
        }
        if ($requireOpenPeriod) {
            $this->assertPostingDate($period, $posting->effectiveAt);
        }
        foreach ($posting->entries as $entry) {
            $account = DB::table('commercial_ledger_accounts')
                ->where('context_reference', $posting->contextReference)
                ->where('stable_reference', $entry['account_reference'])->lockForUpdate()->first(['currency_code']);
            if ($account === null) {
                throw new InvalidArgumentException('Commercial ledger account is unavailable for '.$operation.'.');
            }
            if ($this->stringValue($this->rowValue($account, 'currency_code'), 'Commercial ledger currency')
                !== $posting->currencyCode) {
                throw new InvalidArgumentException('Commercial ledger account currency does not match '.$operation.'.');
            }
        }
    }

    /** @param array<string,mixed> $snapshot */
    private function insertDraft(
        CanonicalIdentifier $journal,
        CommercialLedgerPostingDefinition $posting,
        string $journalKind,
        ?CanonicalIdentifier $linkedJournal,
        array $snapshot,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $encoded = $this->encode($snapshot);
        DB::table('commercial_ledger_journals')->insert([
            'id' => $journal->value,
            'context_reference' => $posting->contextReference,
            'period_reference' => $posting->periodReference,
            'currency_code' => $posting->currencyCode,
            'source_event_reference' => $posting->sourceEventReference,
            'idempotency_key' => $posting->idempotencyKey,
            'state' => 'draft',
            'journal_kind' => $journalKind,
            'linked_journal_id' => $linkedJournal?->value,
            'snapshot' => $encoded,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ($posting->entries as $entry) {
            DB::table('commercial_ledger_entries')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'journal_id' => $journal->value,
                'line_reference' => $entry['line_reference'],
                'account_reference' => $entry['account_reference'],
                'side' => $entry['side'],
                'amount_minor' => $entry['amount_minor'],
                'created_at' => now(),
            ]);
        }
        DB::table('commercial_ledger_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'journal_id' => $journal->value,
            'action' => 'drafted',
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'snapshot' => $encoded,
            'recorded_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $snapshot */
    private function finishDraft(
        CanonicalIdentifier $journal,
        array $snapshot,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        DB::table('commercial_ledger_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'journal_id' => $journal->value,
            'action' => 'posted',
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'snapshot' => $this->encode($snapshot),
            'recorded_at' => now(),
        ]);
        $this->transitionDraft($journal, 'posted');
    }

    private function transitionDraft(CanonicalIdentifier $journal, string $state): void
    {
        if (! in_array($state, ['posted', 'discarded'], true)) {
            throw new InvalidArgumentException('Commercial ledger journal transition is unavailable.');
        }
        $changed = DB::table('commercial_ledger_journals')->where('id', $journal->value)->where('state', 'draft')
            ->update(['state' => $state, 'updated_at' => now()]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Commercial ledger journal is no longer a draft.');
        }
    }

    /** 11.14-A. The source event can predate the authorized accounting period. */
    private function assertPostingDate(object $period, DateTimeImmutable $effectiveAt): void
    {
        if ($effectiveAt < $this->periodBoundary($period, 'starts_at')
            || $effectiveAt >= $this->periodBoundary($period, 'ends_at')) {
            throw new InvalidArgumentException('Commercial posting date is outside the financial period.');
        }
    }

    private function periodBoundary(object $period, string $field): DateTimeImmutable
    {
        return new DateTimeImmutable($this->stringValue($this->rowValue($period, $field), 'Commercial period boundary'));
    }

    private function periodGovernanceBinding(object $period, string $operation, CanonicalIdentifier $actor,
        string $reason, ?CanonicalIdentifier $approvalRequest = null): CommercialLedgerPeriodGovernanceBinding
    {
        return new CommercialLedgerPeriodGovernanceBinding(
            $operation,
            CanonicalIdentifier::fromString($this->stringValue($this->rowValue($period, 'id'),
                'Commercial ledger period identity')),
            $this->stringValue($this->rowValue($period, 'context_reference'), 'Commercial ledger context'),
            $this->stringValue($this->rowValue($period, 'stable_reference'), 'Commercial ledger period reference'),
            $this->stringValue($this->rowValue($period, 'state'), 'Commercial ledger period state'),
            $this->periodBoundary($period, 'starts_at'),
            $this->periodBoundary($period, 'ends_at'),
            $actor,
            $reason,
            $approvalRequest,
        );
    }

    private function assertApprovalReplayBinding(string $evidence, ?CanonicalIdentifier $approvalRequest): void
    {
        if ($approvalRequest === null) {
            if (str_starts_with($evidence, 'approval-request:')) {
                throw new InvalidArgumentException('Commercial financial period reopening approval is unavailable.');
            }

            return;
        }
        $pattern = '/^approval-request:'.preg_quote($approvalRequest->value, '/').':sha256:[a-f0-9]{64}$/D';
        if (preg_match($pattern, $evidence) !== 1) {
            throw new InvalidArgumentException('Commercial financial period reopening approval is unavailable.');
        }
    }

    private function evidenceReference(mixed $reference, string $label): string
    {
        if (! is_string($reference)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $reference) !== 1) {
            throw new InvalidArgumentException($label.' evidence is unavailable.');
        }

        return $reference;
    }

    private function currencyCode(string $value): void
    {
        if ($value !== 'INR') {
            throw new InvalidArgumentException('Commercial ledger currency is unavailable.');
        }
    }

    /** 11.12. Check after exact replay detection under the original journal lock. */
    private function assertReversal(CommercialLedgerCorrectionDefinition $definition): void
    {
        $original = $definition->originalJournal->value;
        if (DB::table('commercial_ledger_journals')->where('linked_journal_id', $original)
            ->where('journal_kind', 'reversal')->where('state', 'posted')->exists()) {
            throw new InvalidArgumentException('Commercial journal has already been reversed.');
        }

        // Group by account and side so splitting lines cannot change the financial effect.
        $remaining = [];
        foreach ($definition->posting->entries as $line) {
            $account = $line['account_reference'];
            $side = $line['side'] === 'credit' ? 'debit' : 'credit';
            $remaining[$account][$side] = ($remaining[$account][$side] ?? 0) + $line['amount_minor'];
        }
        $entries = DB::table('commercial_ledger_entries')->where('journal_id', $original)
            ->get(['account_reference', 'side', 'amount_minor']);
        foreach ($entries as $entry) {
            $account = $this->stringValue($entry->account_reference, 'Commercial reversal account');
            $side = $this->stringValue($entry->side, 'Commercial reversal side');
            $amount = filter_var($entry->amount_minor, FILTER_VALIDATE_INT);
            if ($amount === false || $amount < 1 || ($remaining[$account][$side] ?? 0) < $amount) {
                throw new InvalidArgumentException('Commercial reversal does not offset the original.');
            }
            $remaining[$account][$side] -= $amount;
            if ($remaining[$account][$side] === 0) {
                unset($remaining[$account][$side]);
                if ($remaining[$account] === []) {
                    unset($remaining[$account]);
                }
            }
        }
        if ($remaining !== []) {
            throw new InvalidArgumentException('Commercial reversal does not offset the original.');
        }
    }

    private function lock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    /** Serialize overlap checks and lifecycle changes across one ledger context. */
    private function lockPeriodContext(string $contextReference): void
    {
        $this->lock('commercial-ledger-period-context:'.$contextReference);
    }

    /** @param array<string,mixed> $snapshot */
    private function periodHistory(string $periodId, ?string $fromState, string $toState, string $action,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        DB::table('commercial_ledger_period_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'period_id' => $periodId,
            'from_state' => $fromState,
            'to_state' => $toState,
            'action' => $action,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'snapshot' => $this->encode($snapshot),
            'recorded_at' => now(),
        ]);
    }

    private function reference(string $value, string $label): void
    {
        if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
            || preg_match('/[\r\n\x00]/', $value) === 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $value) !== 1) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
    }

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial ledger reason is unavailable.');
        }
    }

    /** @param array<array-key,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial ledger snapshot is unavailable.', previous: $exception);
        }
    }

    /** @return array<string,mixed> */
    private function decode(string $value): array
    {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial ledger snapshot is unavailable.', previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Commercial ledger snapshot is unavailable.');
        }

        $result = [];
        foreach ($decoded as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial ledger snapshot is unavailable.');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed>
     */
    private function canonical(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item) && ! array_is_list($item)) {
                $item = $this->canonical($item);
            } elseif (is_array($item)) {
                foreach ($item as &$listItem) {
                    if (is_array($listItem) && ! array_is_list($listItem)) {
                        $listItem = $this->canonical($listItem);
                    }
                }
                unset($listItem);
            }
        }
        unset($item);
        ksort($value);

        return $value;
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
}
