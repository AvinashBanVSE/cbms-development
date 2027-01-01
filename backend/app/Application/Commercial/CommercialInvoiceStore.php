<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists independent commercial invoice records and their bounded lifecycle. */
final readonly class CommercialInvoiceStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function createDraft(
        CommercialInvoiceDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->assertAccountContext($definition->commercialAccountReference, $definition->contextReference);
            $snapshot = $definition->canonicalSnapshot();
            $this->lock('commercial-invoice:'.$definition->commercialAccountReference.':'.$snapshot);
            $existing = DB::table('commercial_invoices')
                ->where('commercial_account_reference', $definition->commercialAccountReference)
                ->whereRaw('snapshot = ?::jsonb', [$snapshot])
                ->lockForUpdate()->first();
            if ($existing !== null) {
                $this->assertInvoiceDefinitionIntegrity($existing);
                $id = CanonicalIdentifier::fromString($this->stringValue(
                    $this->rowValue($existing, 'id'), 'Commercial invoice identity',
                ));
                $state = CommercialInvoiceState::tryFrom($this->stringValue(
                    $this->rowValue($existing, 'state'), 'Commercial invoice state',
                ));
                if ($state === null
                    || $this->stringValue($this->rowValue($existing, 'context_reference'),
                        'Commercial invoice context') !== $definition->contextReference
                    || $this->stringValue($this->rowValue($existing, 'currency'), 'Commercial invoice currency')
                        !== $definition->currency
                    || $this->integerValue($this->rowValue($existing, 'total_minor')) !== $definition->totalMinor()
                    || ! $this->sameInstant($this->rowValue($existing, 'due_at'), $definition->dueAt)
                    || $this->stringValue($this->rowValue($existing, 'seller_reference'), 'Commercial invoice seller')
                        !== $definition->responsibility->sellerReference
                    || $this->stringValue($this->rowValue($existing, 'issuer_reference'), 'Commercial invoice issuer')
                        !== $definition->responsibility->issuerReference
                    || $this->stringValue($this->rowValue($existing, 'billing_party_reference'),
                        'Commercial invoice billing party') !== $definition->responsibility->billingPartyReference
                    || $this->stringValue($this->rowValue($existing, 'tax_context_reference'),
                        'Commercial invoice tax context') !== $definition->responsibility->taxContextReference) {
                    throw new InvalidArgumentException('Commercial invoice idempotency binding is unavailable.');
                }
                $revision = $this->integerValue($this->rowValue($existing, 'revision'));
                $this->authority->verify('commercial_invoices.create', $actor, [
                    'invoice_id' => $id->value,
                    'state' => $state->value,
                    'revision' => $revision,
                    'snapshot' => $snapshot,
                ], [
                    'invoice_id' => $id->value,
                    'state' => $state->value,
                    'revision' => $revision,
                    'total_minor' => $definition->totalMinor(),
                    'snapshot' => $snapshot,
                    'replay' => true,
                ], $reason);

                return $id;
            }
            $id = CanonicalIdentifier::generate();
            $after = ['invoice_id' => $id->value, 'state' => CommercialInvoiceState::Draft->value,
                'total_minor' => $definition->totalMinor(), 'snapshot' => $snapshot];
            $this->authority->verify('commercial_invoices.create', $actor, [], $after, $reason);
            DB::table('commercial_invoices')->insert([
                'id' => $id->value, 'context_reference' => $definition->contextReference,
                'commercial_account_reference' => $definition->commercialAccountReference,
                'seller_reference' => $definition->responsibility->sellerReference,
                'issuer_reference' => $definition->responsibility->issuerReference,
                'billing_party_reference' => $definition->responsibility->billingPartyReference,
                'tax_context_reference' => $definition->responsibility->taxContextReference,
                'currency' => $definition->currency, 'due_at' => $definition->dueAt,
                'total_minor' => $definition->totalMinor(), 'state' => CommercialInvoiceState::Draft->value,
                'revision' => 1, 'snapshot' => $snapshot, 'actor_reference' => $actor->value,
                'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($definition->lines as $line) {
                DB::table('commercial_invoice_lines')->insert([
                    'id' => CanonicalIdentifier::generate()->value, 'invoice_id' => $id->value,
                    'line_reference' => $line['line_reference'], 'source_reference' => $line['source_reference'],
                    'product_reference' => $line['product_reference'], 'product_version' => $line['product_version'],
                    'price_reference' => $line['price_reference'], 'quantity' => $line['quantity'],
                    'amount_minor' => $line['amount_minor'], 'snapshot' => json_encode($line, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
            $this->history($id->value, 1, CommercialInvoiceState::Draft, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function issue(CanonicalIdentifier $invoice, int $expectedRevision, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);
        $execution = app(ExecutionTransaction::class);
        $revision = $execution->execute(
            'commercial',
            'commercial.invoice.issue',
            'invoice:'.$invoice->value,
            'revision:'.$expectedRevision,
            hash('sha256', json_encode([$invoice->value, $expectedRevision], JSON_THROW_ON_ERROR)),
            $actor->value,
            function (string $attempt) use ($invoice, $expectedRevision, $actor, $reason, $execution): string {
                $revision = $this->transition($invoice, $expectedRevision, CommercialInvoiceState::Open,
                    $actor, $reason);
                $snapshot = $this->snapshot($invoice);
                $execution->recordEvent($attempt, CommercialEventContracts::INVOICE_ISSUED, 'commercial', [
                    'invoice_id' => $invoice->value,
                    'commercial_account_reference' => $snapshot['commercial_account_reference'],
                ]);

                return (string) $revision;
            },
            onCommittedReplay: function () use ($invoice, $expectedRevision, $actor, $reason): void {
                $this->assertIssueReplay($invoice, $expectedRevision, $actor, $reason);
            },
        );

        return (int) $revision;
    }

    public function markPastDue(CanonicalIdentifier $invoice, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($invoice, $expectedRevision, $actor, $reason): int {
            $row = $this->lockInvoice($invoice, $expectedRevision);
            $state = CommercialInvoiceState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial invoice state'));
            if (! in_array($state, [CommercialInvoiceState::Open, CommercialInvoiceState::PartiallyPaid], true)
                || CarbonImmutable::now()->lt(CarbonImmutable::parse($this->stringValue($this->rowValue($row,
                    'due_at'), 'Commercial invoice due time')))) {
                throw new InvalidArgumentException('Commercial invoice is not past due.');
            }

            return $this->applyTransition($row, $expectedRevision, $state, CommercialInvoiceState::PastDue,
                $actor, $reason);
        }, 3);
    }

    public function void(CanonicalIdentifier $invoice, int $expectedRevision,
        CommercialInvoiceGovernanceEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        return $this->governedTransition($invoice, $expectedRevision, CommercialInvoiceState::Void,
            $evidence, $actor, $reason, [CommercialInvoiceState::Draft, CommercialInvoiceState::Open,
                CommercialInvoiceState::PastDue]);
    }

    public function markUncollectible(CanonicalIdentifier $invoice, int $expectedRevision,
        CommercialInvoiceGovernanceEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        return $this->governedTransition($invoice, $expectedRevision, CommercialInvoiceState::Uncollectible,
            $evidence, $actor, $reason, [CommercialInvoiceState::Open, CommercialInvoiceState::PartiallyPaid,
                CommercialInvoiceState::PastDue]);
    }

    public function reopenUncollectible(CanonicalIdentifier $invoice, int $expectedRevision,
        CommercialInvoiceGovernanceEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($invoice, $expectedRevision, $evidence, $actor, $reason): int {
            $row = $this->lockInvoice($invoice, $expectedRevision);
            if ($this->stringValue($this->rowValue($row, 'state'), 'Commercial invoice state')
                !== CommercialInvoiceState::Uncollectible->value) {
                throw new InvalidArgumentException('Commercial invoice is not eligible for recovery.');
            }
            $allocated = $this->integerValue(DB::table('commercial_payment_allocations')
                ->where('invoice_id', $invoice->value)->sum('amount_minor'));
            $total = $this->integerValue($this->rowValue($row, 'total_minor'));
            if ($allocated >= $total) {
                throw new InvalidArgumentException('Commercial invoice recovery cannot bypass paid state.');
            }
            $dueAt = $this->stringValue($this->rowValue($row, 'due_at'), 'Commercial invoice due time');
            $target = CarbonImmutable::now()->gte(CarbonImmutable::parse($dueAt))
                ? CommercialInvoiceState::PastDue
                : ($allocated > 0 ? CommercialInvoiceState::PartiallyPaid : CommercialInvoiceState::Open);

            return $this->applyGovernedTransition($row, $expectedRevision, $target, $evidence, $actor, $reason);
        }, 3);
    }

    /** @return array<string,mixed> */
    public function snapshot(CanonicalIdentifier $invoice): array
    {
        $row = DB::table('commercial_invoices')->where('id', $invoice->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial invoice is unavailable.');
        }
        $this->assertInvoiceDefinitionIntegrity($row);

        return ['invoice_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial invoice identity'),
            'context_reference' => $this->stringValue($this->rowValue($row, 'context_reference'),
                'Commercial invoice context'), 'commercial_account_reference' => $this->stringValue(
                    $this->rowValue($row, 'commercial_account_reference'), 'Commercial invoice account'),
            'responsibility' => [
                'seller_reference' => $this->optionalStringValue($this->rowValue($row, 'seller_reference'),
                    'Commercial invoice seller'),
                'issuer_reference' => $this->optionalStringValue($this->rowValue($row, 'issuer_reference'),
                    'Commercial invoice issuer'),
                'billing_party_reference' => $this->optionalStringValue($this->rowValue($row, 'billing_party_reference'),
                    'Commercial invoice billing party'),
                'tax_context_reference' => $this->optionalStringValue($this->rowValue($row, 'tax_context_reference'),
                    'Commercial invoice tax context'),
            ],
            'currency' => $this->stringValue($this->rowValue($row, 'currency'), 'Commercial invoice currency'),
            'total_minor' => $this->integerValue($this->rowValue($row, 'total_minor')),
            'state' => $this->stringValue($this->rowValue($row, 'state'), 'Commercial invoice state'),
            'revision' => $this->integerValue($this->rowValue($row, 'revision'))];
    }

    private function transition(CanonicalIdentifier $invoice, int $expectedRevision, CommercialInvoiceState $target,
        CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($invoice, $expectedRevision, $target, $actor, $reason): int {
            $row = $this->lockInvoice($invoice, $expectedRevision);
            $from = CommercialInvoiceState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial invoice state'));
            if ($from !== CommercialInvoiceState::Draft || $target !== CommercialInvoiceState::Open) {
                throw new InvalidArgumentException('Commercial invoice transition is unavailable.');
            }

            $issued = $this->applyTransition($row, $expectedRevision, $from, $target, $actor, $reason);
            // 11.10: preserve both events, with no synthetic payment or allocation.
            if ($this->rowValue($row, 'total_minor') !== 0 && $this->rowValue($row, 'total_minor') !== '0') {
                return $issued;
            }

            return $this->applyTransition($this->lockInvoice($invoice, $issued), $issued,
                CommercialInvoiceState::Open, CommercialInvoiceState::Paid, $actor, $reason);
        }, 3);
    }

    private function assertIssueReplay(CanonicalIdentifier $invoice, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): void
    {
        SecurityChangeFence::acquire();
        $row = DB::table('commercial_invoices')->where('id', $invoice->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial invoice replay is unavailable.');
        }
        $this->assertInvoiceDefinitionIntegrity($row);
        $expectedAccount = $this->stringValue($this->rowValue($row, 'commercial_account_reference'),
            'Commercial invoice account');
        $attempt = DB::table('execution_attempts')->where('owner', 'commercial')
            ->where('operation', 'commercial.invoice.issue')->where('context_key', 'invoice:'.$invoice->value)
            ->where('request_key', 'revision:'.$expectedRevision)->where('status', 'committed')->first();
        $events = $attempt === null ? collect() : DB::table('durable_outbox')->where('attempt_id', $attempt->id)
            ->where('owner', 'commercial')->where('event', CommercialEventContracts::INVOICE_ISSUED)
            ->get(['payload']);
        $eventPayload = $events->count() === 1
            ? json_decode($this->stringValue($events->first()->payload, 'Commercial invoice event payload'), true)
            : null;
        if ($eventPayload !== [
            'invoice_id' => $invoice->value,
            'commercial_account_reference' => $expectedAccount,
        ]) {
            throw new InvalidArgumentException('Commercial invoice issue replay is unavailable.');
        }
        $openHistory = DB::table('commercial_invoice_history')->where('invoice_id', $invoice->value)
            ->where('revision', $expectedRevision + 1)->where('state', CommercialInvoiceState::Open->value)
            ->where('actor_reference', $actor->value)->where('reason', $reason)->exists();
        if (! $openHistory) {
            throw new InvalidArgumentException('Commercial invoice issue replay is unavailable.');
        }
        $this->authority->verify('commercial_invoices.transition', $actor, [
            'invoice_id' => $invoice->value, 'state' => CommercialInvoiceState::Draft->value,
            'revision' => $expectedRevision,
        ], [
            'invoice_id' => $invoice->value, 'from_state' => CommercialInvoiceState::Draft->value,
            'to_state' => CommercialInvoiceState::Open->value, 'revision' => $expectedRevision + 1,
            'replay' => true,
        ], $reason);

        if ($this->integerValue($this->rowValue($row, 'total_minor')) === 0) {
            $paidHistory = DB::table('commercial_invoice_history')->where('invoice_id', $invoice->value)
                ->where('revision', $expectedRevision + 2)->where('state', CommercialInvoiceState::Paid->value)
                ->where('actor_reference', $actor->value)->where('reason', $reason)->exists();
            if (! $paidHistory) {
                throw new InvalidArgumentException('Commercial invoice issue replay is unavailable.');
            }
            $this->authority->verify('commercial_invoices.transition', $actor, [
                'invoice_id' => $invoice->value, 'state' => CommercialInvoiceState::Open->value,
                'revision' => $expectedRevision + 1,
            ], [
                'invoice_id' => $invoice->value, 'from_state' => CommercialInvoiceState::Open->value,
                'to_state' => CommercialInvoiceState::Paid->value, 'revision' => $expectedRevision + 2,
                'replay' => true,
            ], $reason);
        }
    }

    /** @param list<CommercialInvoiceState> $allowedFrom */
    private function governedTransition(CanonicalIdentifier $invoice, int $expectedRevision,
        CommercialInvoiceState $target, CommercialInvoiceGovernanceEvidence $evidence,
        CanonicalIdentifier $actor, string $reason, array $allowedFrom): int
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($invoice, $expectedRevision, $target, $evidence, $actor, $reason,
            $allowedFrom): int {
            $row = $this->lockInvoice($invoice, $expectedRevision);
            $from = CommercialInvoiceState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial invoice state'));
            if (! in_array($from, $allowedFrom, true)) {
                throw new InvalidArgumentException('Commercial invoice transition is unavailable.');
            }

            return $this->applyGovernedTransition($row, $expectedRevision, $target, $evidence, $actor, $reason);
        }, 3);
    }

    private function applyGovernedTransition(object $row, int $expectedRevision, CommercialInvoiceState $target,
        CommercialInvoiceGovernanceEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        SecurityChangeFence::acquire();
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial invoice identity');
        $from = CommercialInvoiceState::from($this->stringValue($this->rowValue($row, 'state'),
            'Commercial invoice state'));
        $next = $expectedRevision + 1;
        $after = ['invoice_id' => $id, 'from_state' => $from->value, 'to_state' => $target->value,
            'evidence_reference' => $evidence->reference, 'revision' => $next];
        $this->authority->verify('commercial_invoices.governed_transition', $actor,
            ['invoice_id' => $id, 'state' => $from->value, 'revision' => $expectedRevision], $after, $reason);
        DB::table('commercial_invoices')->where('id', $id)->update([
            'state' => $target->value, 'revision' => $next, 'actor_reference' => $actor->value,
            'reason' => $reason, 'updated_at' => now(),
        ]);
        $this->history($id, $next, $target, $actor, $reason, $after);

        return $next;
    }

    private function applyTransition(object $row, int $expectedRevision, CommercialInvoiceState $from,
        CommercialInvoiceState $target, CanonicalIdentifier $actor, string $reason): int
    {
        SecurityChangeFence::acquire();
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial invoice identity');
        $next = $expectedRevision + 1;
        $after = ['invoice_id' => $id, 'from_state' => $from->value, 'to_state' => $target->value, 'revision' => $next];
        $this->authority->verify('commercial_invoices.transition', $actor,
            ['invoice_id' => $id, 'state' => $from->value, 'revision' => $expectedRevision], $after, $reason);
        DB::table('commercial_invoices')->where('id', $id)->update([
            'state' => $target->value, 'revision' => $next, 'actor_reference' => $actor->value,
            'reason' => $reason, 'updated_at' => now(),
        ]);
        $this->history($id, $next, $target, $actor, $reason, $after);

        return $next;
    }

    private function lockInvoice(CanonicalIdentifier $invoice, int $expectedRevision): object
    {
        SecurityChangeFence::acquire();
        $row = DB::table('commercial_invoices')->where('id', $invoice->value)->lockForUpdate()->first();
        if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
            throw new InvalidArgumentException('Commercial invoice is unavailable for transition.');
        }
        $this->assertInvoiceDefinitionIntegrity($row);

        return $row;
    }

    private function assertInvoiceDefinitionIntegrity(object $row): void
    {
        $encoded = $this->stringValue($this->rowValue($row, 'snapshot'), 'Commercial invoice snapshot');
        try {
            $snapshot = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($snapshot) || array_is_list($snapshot)
                || ! is_array($snapshot['responsibility'] ?? null) || array_is_list($snapshot['responsibility'])
                || ! is_array($snapshot['lines'] ?? null) || ! array_is_list($snapshot['lines'])
                || ! is_string($snapshot['context_reference'] ?? null)
                || ! is_string($snapshot['commercial_account_reference'] ?? null)
                || ! is_string($snapshot['currency'] ?? null) || ! is_string($snapshot['due_at'] ?? null)
                || ! is_int($snapshot['total_minor'] ?? null)) {
                throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.');
            }
            $responsibility = $snapshot['responsibility'];
            $definition = new CommercialInvoiceDefinition(
                $snapshot['context_reference'],
                $snapshot['commercial_account_reference'],
                $snapshot['currency'],
                CommercialInstant::parse($snapshot['due_at']),
                $snapshot['lines'],
                new CommercialInvoiceResponsibilityContext(
                    $this->stringValue($responsibility['seller_reference'] ?? null, 'Commercial invoice seller'),
                    $this->stringValue($responsibility['issuer_reference'] ?? null, 'Commercial invoice issuer'),
                    $this->stringValue($responsibility['billing_party_reference'] ?? null,
                        'Commercial invoice billing party'),
                    $this->stringValue($responsibility['tax_context_reference'] ?? null,
                        'Commercial invoice tax context'),
                ),
            );
            $canonical = json_decode($definition->canonicalSnapshot(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException|InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.',
                previous: $exception);
        }

        if ($canonical != $snapshot
            || $definition->contextReference !== $this->stringValue($this->rowValue($row, 'context_reference'),
                'Commercial invoice context')
            || $definition->commercialAccountReference !== $this->stringValue(
                $this->rowValue($row, 'commercial_account_reference'), 'Commercial invoice account')
            || $definition->responsibility->sellerReference !== $this->stringValue(
                $this->rowValue($row, 'seller_reference'), 'Commercial invoice seller')
            || $definition->responsibility->issuerReference !== $this->stringValue(
                $this->rowValue($row, 'issuer_reference'), 'Commercial invoice issuer')
            || $definition->responsibility->billingPartyReference !== $this->stringValue(
                $this->rowValue($row, 'billing_party_reference'), 'Commercial invoice billing party')
            || $definition->responsibility->taxContextReference !== $this->stringValue(
                $this->rowValue($row, 'tax_context_reference'), 'Commercial invoice tax context')
            || $definition->currency !== $this->stringValue($this->rowValue($row, 'currency'),
                'Commercial invoice currency')
            || ! $this->sameInstant($this->rowValue($row, 'due_at'), $definition->dueAt)
            || $definition->totalMinor() !== $this->integerValue($this->rowValue($row, 'total_minor'))) {
            throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.');
        }

        $persisted = DB::table('commercial_invoice_lines')->where('invoice_id',
            $this->stringValue($this->rowValue($row, 'id'), 'Commercial invoice identity'))
            ->get(['line_reference', 'source_reference', 'product_reference', 'product_version',
                'price_reference', 'quantity', 'amount_minor', 'snapshot']);
        if ($persisted->count() !== count($definition->lines)) {
            throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.');
        }
        $persistedByReference = [];
        foreach ($persisted as $line) {
            $reference = $this->stringValue($this->rowValue($line, 'line_reference'), 'Commercial invoice line');
            if (isset($persistedByReference[$reference])) {
                throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.');
            }
            $lineSnapshot = $this->stringValue($this->rowValue($line, 'snapshot'), 'Commercial invoice line snapshot');
            try {
                $lineValues = json_decode($lineSnapshot, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.',
                    previous: $exception);
            }
            $persistedByReference[$reference] = [
                'line_reference' => $reference,
                'source_reference' => $this->stringValue($this->rowValue($line, 'source_reference'),
                    'Commercial invoice source'),
                'product_reference' => $this->stringValue($this->rowValue($line, 'product_reference'),
                    'Commercial invoice product'),
                'product_version' => $this->integerValue($this->rowValue($line, 'product_version')),
                'price_reference' => $this->stringValue($this->rowValue($line, 'price_reference'),
                    'Commercial invoice price'),
                'quantity' => $this->integerValue($this->rowValue($line, 'quantity')),
                'amount_minor' => $this->integerValue($this->rowValue($line, 'amount_minor')),
                'snapshot' => $lineValues,
            ];
        }
        foreach ($definition->lines as $line) {
            $storedLine = $persistedByReference[$line['line_reference']] ?? null;
            if ($storedLine === null) {
                throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.');
            }
            foreach ($line as $key => $value) {
                if ($storedLine[$key] !== $value) {
                    throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.');
                }
            }
            if ($storedLine['snapshot'] != $line) {
                throw new InvalidArgumentException('Commercial invoice snapshot integrity check failed.');
            }
        }
    }

    private function assertAccountContext(string $accountReference, string $contextReference): void
    {
        $row = DB::table('commercial_accounts')->where('stable_reference', $accountReference)->first();
        if ($row === null || $this->stringValue($this->rowValue($row, 'provider_context_reference'),
            'Commercial account provider context') !== $contextReference) {
            throw new InvalidArgumentException('Commercial invoice account context is unavailable.');
        }
    }

    private function sameInstant(mixed $stored, \DateTimeImmutable $expected): bool
    {
        if (! is_string($stored)) {
            return false;
        }
        try {
            return CarbonImmutable::parse($stored)->format('U.u') === $expected->format('U.u');
        } catch (\Throwable) {
            return false;
        }
    }

    private function history(string $invoiceId, int $revision, CommercialInvoiceState $state,
        CanonicalIdentifier $actor, string $reason, mixed $snapshot): void
    {
        try {
            $encoded = is_string($snapshot) ? $snapshot
                : json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial invoice history is unavailable.', previous: $exception);
        }
        DB::table('commercial_invoice_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'invoice_id' => $invoiceId, 'revision' => $revision,
            'state' => $state->value, 'actor_reference' => $actor->value, 'reason' => $reason,
            'snapshot' => $encoded, 'recorded_at' => now(),
        ]);
    }

    private function lock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || preg_match('//u', $reason) !== 1
            || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Commercial invoice reason is unavailable.');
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

    private function optionalStringValue(mixed $value, string $label): ?string
    {
        return $value === null ? null : $this->stringValue($value, $label);
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }
}
