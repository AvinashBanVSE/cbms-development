<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

/** Append-only preference revisions; account and context boundaries are exact. */
final class DatabaseNotificationPreferenceFactStore implements NotificationPreferenceFactStore
{
    private const TABLE = 'communication_notification_preference_facts';

    public function append(NotificationPreferenceFact $fact, CanonicalIdentifier $actor, string $reason): int
    {
        if (DB::transactionLevel() < 1 || $actor->value !== $fact->recipientAccountReference
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Notification preference change is unavailable.');
        }
        $account = CanonicalIdentifier::fromString($fact->recipientAccountReference);
        $lockedAccount = DB::table('user_masters')->where('id', $account->value)->lockForUpdate()->first(['id']);
        if ($lockedAccount === null) {
            throw new InvalidArgumentException('Notification preference account is unavailable.');
        }

        $base = DB::table(self::TABLE)->where('recipient_account_reference', $fact->recipientAccountReference)
            ->where('account_context_reference', $fact->accountContextReference)
            ->where('scope_level', $fact->scopeLevel)->where('scope_reference', $fact->scopeReference);
        $sameEvidence = (clone $base)->where('evidence_reference', $fact->evidenceReference)->lockForUpdate()->first();
        if ($sameEvidence !== null) {
            if ($sameEvidence->value !== $fact->value->value) {
                throw new InvalidArgumentException('Notification preference evidence identity conflicts.');
            }

            return (int) $sameEvidence->revision;
        }
        $scope = (clone $base)->orderByDesc('revision')->lockForUpdate()->first();
        $revision = $scope === null ? 1 : (int) $scope->revision + 1;
        DB::table(self::TABLE)->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'recipient_account_reference' => $fact->recipientAccountReference,
            'account_context_reference' => $fact->accountContextReference,
            'scope_level' => $fact->scopeLevel,
            'scope_reference' => $fact->scopeReference,
            'value' => $fact->value->value,
            'evidence_reference' => $fact->evidenceReference,
            'revision' => $revision,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'recorded_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP'),
        ]);

        return $revision;
    }

    public function currentForAccountContext(string $recipientAccountReference, string $accountContextReference): array
    {
        CanonicalIdentifier::fromString($recipientAccountReference);
        foreach ([$accountContextReference] as $reference) {
            if ($reference === '' || trim($reference) !== $reference || mb_strlen($reference) > 150
                || preg_match('/[\r\n\x00]/', $reference) === 1) {
                throw new InvalidArgumentException('Notification preference context is unavailable.');
            }
        }
        $rows = DB::table(self::TABLE)->where('recipient_account_reference', $recipientAccountReference)
            ->where('account_context_reference', $accountContextReference)
            ->orderBy('scope_level')->orderBy('scope_reference')->orderByDesc('revision')->get();
        $facts = [];
        $seen = [];
        foreach ($rows as $row) {
            $scope = $row->scope_level.'|'.$row->scope_reference;
            if (isset($seen[$scope])) {
                continue;
            }
            $seen[$scope] = true;
            try {
                $facts[] = new NotificationPreferenceFact(
                    $row->recipient_account_reference,
                    $row->account_context_reference,
                    $row->scope_level,
                    $row->scope_reference,
                    NotificationPreferenceValue::from($row->value),
                    $row->evidence_reference,
                );
            } catch (\Throwable $exception) {
                throw new UnexpectedValueException('Notification preference evidence is unavailable.', previous: $exception);
            }
        }

        return $facts;
    }
}
