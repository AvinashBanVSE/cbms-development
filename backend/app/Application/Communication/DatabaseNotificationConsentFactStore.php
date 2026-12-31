<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

/** Reads only consent evidence applicable to one exact account and delivery scope. */
final class DatabaseNotificationConsentFactStore implements NotificationConsentFactStore
{
    private const TABLE = 'communication_notification_consent_facts';

    public function append(NotificationConsentFact $fact): void
    {
        $identity = [
            'recipient_account_reference' => $fact->recipientAccountReference,
            'account_context_reference' => $fact->accountContextReference,
            'source_reference' => $fact->sourceReference,
            'evidence_reference' => $fact->evidenceReference,
        ];
        $values = [
            ...$identity,
            'id' => CanonicalIdentifier::generate()->value,
            'business_context_reference' => $fact->businessContextReference,
            'sender_identity_reference' => $fact->senderIdentityReference,
            'purpose' => $fact->purpose,
            'channel' => $fact->channel,
            'endpoint_reference' => $fact->endpointReference,
            'statement_version' => $fact->statementVersion,
            'operation' => $fact->operation->value,
            'effective_at' => $fact->effectiveAt->utc()->format('Y-m-d H:i:s.uP'),
            'valid_until' => $fact->validUntil?->utc()->format('Y-m-d H:i:s.uP'),
            'recorded_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP'),
        ];

        DB::transaction(function () use ($identity, $values): void {
            SecurityChangeFence::acquire();
            DB::table(self::TABLE)->insertOrIgnore($values);
            $existing = DB::table(self::TABLE)->where($identity)->first();
            if ($existing === null) {
                throw new UnexpectedValueException('Notification consent evidence could not be recorded.');
            }
            foreach (['business_context_reference', 'sender_identity_reference', 'purpose', 'channel',
                'endpoint_reference', 'statement_version', 'operation', 'effective_at', 'valid_until'] as $column) {
                $stored = $existing->{$column};
                $requested = $values[$column];
                if ($column === 'effective_at' || $column === 'valid_until') {
                    $same = $stored === null || $requested === null
                        ? $stored === $requested
                        : CarbonImmutable::parse($stored)->equalTo(CarbonImmutable::parse($requested));
                } else {
                    $same = $stored === $requested;
                }
                if (! $same) {
                    throw new InvalidArgumentException('Notification consent evidence identity is conflicting.');
                }
            }
        });
    }

    public function forScope(NotificationConsentScope $scope): array
    {
        $query = DB::table(self::TABLE)
            ->where('recipient_account_reference', $scope->recipientAccountReference)
            ->where('account_context_reference', $scope->accountContextReference);

        foreach ([
            'business_context_reference' => $scope->businessContextReference,
            'sender_identity_reference' => $scope->senderIdentityReference,
            'purpose' => $scope->purpose,
            'channel' => $scope->channel,
            'endpoint_reference' => $scope->endpointReference,
            'statement_version' => $scope->statementVersion,
        ] as $column => $value) {
            $query->where(static function ($nested) use ($column, $value): void {
                $nested->whereNull($column)->orWhere($column, $value);
            });
        }

        $rows = $query->orderBy('effective_at')->orderBy('id')->get();
        $facts = [];
        foreach ($rows as $row) {
            try {
                $facts[] = new NotificationConsentFact(
                    NotificationConsentOperation::from($row->operation),
                    $row->recipient_account_reference,
                    $row->account_context_reference,
                    $row->business_context_reference,
                    $row->sender_identity_reference,
                    $row->purpose,
                    $row->channel,
                    $row->endpoint_reference,
                    $row->statement_version,
                    CarbonImmutable::parse($row->effective_at),
                    $row->valid_until === null ? null : CarbonImmutable::parse($row->valid_until),
                    $row->source_reference,
                    $row->evidence_reference,
                );
            } catch (\Throwable $exception) {
                throw new UnexpectedValueException('Notification consent evidence is unavailable.', previous: $exception);
            }
        }

        return $facts;
    }
}
