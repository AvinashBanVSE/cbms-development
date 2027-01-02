<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists authorized immutable versions of supported ledger posting mappings. */
final readonly class CommercialLedgerPostingTemplateStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function register(
        CommercialLedgerPostingTemplateDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $lockKey = 'commercial-ledger-posting-template:'.$definition->contextReference.':'
                .CommercialEventContracts::PAYMENT_ALLOCATED;
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$lockKey]);
            $existing = DB::table('commercial_ledger_posting_templates')
                ->where('context_reference', $definition->contextReference)
                ->where('template_reference', $definition->templateReference)
                ->where('version', $definition->version)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($this->storedDefinition($existing) !== $this->encode($definition->toArray())) {
                    throw new InvalidArgumentException('Commercial ledger posting template version conflicts.');
                }
                $id = CanonicalIdentifier::fromString($this->stringValue($existing->id,
                    'Commercial ledger posting template identity'));
                $this->authority->verify('commercial_ledger_posting_templates.register', $actor, [], [
                    'template_id' => $id->value, 'template' => $definition->toArray(), 'replay' => true,
                ], $reason);

                return $id;
            }

            $latestVersion = DB::table('commercial_ledger_posting_templates')
                ->where('context_reference', $definition->contextReference)
                ->where('template_reference', $definition->templateReference)
                ->max('version');
            if (is_numeric($latestVersion) && $definition->version <= (int) $latestVersion) {
                throw new InvalidArgumentException('Commercial ledger posting template version is not increasing.');
            }

            $overlap = DB::table('commercial_ledger_posting_templates')
                ->where('context_reference', $definition->contextReference)
                ->where('source_event', CommercialEventContracts::PAYMENT_ALLOCATED)
                ->where('effective_from', '<', $definition->effectiveUntil === null
                    ? '9999-12-31T23:59:59.999999Z' : CommercialInstant::encode($definition->effectiveUntil))
                ->where(function (Builder $query) use ($definition): void {
                    $query->whereNull('effective_until')
                        ->orWhere('effective_until', '>', CommercialInstant::encode($definition->effectiveFrom));
                })->sharedLock()->exists();
            if ($overlap) {
                throw new InvalidArgumentException('Commercial ledger posting template effective terms overlap.');
            }

            foreach ([$definition->debitAccountReference, $definition->creditAccountReference] as $accountReference) {
                if (! DB::table('commercial_ledger_accounts')->where('context_reference', $definition->contextReference)
                    ->where('stable_reference', $accountReference)->where('currency_code', 'INR')->sharedLock()->exists()) {
                    throw new InvalidArgumentException('Commercial ledger posting template account is unavailable.');
                }
            }

            $id = CanonicalIdentifier::generate();
            $this->authority->verify('commercial_ledger_posting_templates.register', $actor, [], [
                'template_id' => $id->value, 'template' => $definition->toArray(),
            ], $reason);
            DB::table('commercial_ledger_posting_templates')->insert([
                'id' => $id->value,
                'context_reference' => $definition->contextReference,
                'template_reference' => $definition->templateReference,
                'version' => $definition->version,
                'source_event' => CommercialEventContracts::PAYMENT_ALLOCATED,
                'currency_code' => 'INR',
                'debit_line_reference' => $definition->debitLineReference,
                'debit_account_reference' => $definition->debitAccountReference,
                'credit_line_reference' => $definition->creditLineReference,
                'credit_account_reference' => $definition->creditAccountReference,
                'effective_from' => CommercialInstant::encode($definition->effectiveFrom),
                'effective_until' => $definition->effectiveUntil === null
                    ? null : CommercialInstant::encode($definition->effectiveUntil),
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    private function storedDefinition(object $row): string
    {
        $definition = [
            'context_reference' => $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial ledger context'),
            'template_reference' => $this->stringValue($this->rowValue($row, 'template_reference'), 'Commercial ledger template'),
            'version' => $this->integerValue($this->rowValue($row, 'version')),
            'source_event' => $this->stringValue($this->rowValue($row, 'source_event'), 'Commercial ledger source event'),
            'currency_code' => $this->stringValue($this->rowValue($row, 'currency_code'), 'Commercial ledger currency'),
            'debit_line_reference' => $this->stringValue($this->rowValue($row, 'debit_line_reference'), 'Commercial debit line'),
            'debit_account_reference' => $this->stringValue($this->rowValue($row, 'debit_account_reference'), 'Commercial debit account'),
            'credit_line_reference' => $this->stringValue($this->rowValue($row, 'credit_line_reference'), 'Commercial credit line'),
            'credit_account_reference' => $this->stringValue($this->rowValue($row, 'credit_account_reference'), 'Commercial credit account'),
            'effective_from' => CommercialInstant::encode(CarbonImmutable::parse(
                $this->stringValue($this->rowValue($row, 'effective_from'), 'Commercial template effective start'),
            )),
            'effective_until' => $this->rowValue($row, 'effective_until') === null
                ? null : CommercialInstant::encode(CarbonImmutable::parse(
                    $this->stringValue($this->rowValue($row, 'effective_until'), 'Commercial template effective end'),
                )),
        ];

        return $this->encode($definition);
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial ledger posting template is unavailable.', previous: $exception);
        }
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Commercial ledger template version is unavailable.');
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

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial ledger posting template reason is unavailable.');
        }
    }
}
