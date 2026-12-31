<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Own-account preference changes pass current central authority before append-only persistence. */
final readonly class AuthorizedNotificationPreferenceOperations
{
    public function __construct(
        private DatabaseNotificationPreferenceFactStore $facts,
        private AuthorityChangeGuard $authority,
        private NotificationPreferenceEvaluator $evaluator = new NotificationPreferenceEvaluator,
    ) {}

    /** @param array<string,list<string>> $applicableScopeReferences */
    public function assessOwn(
        CanonicalIdentifier $actor,
        string $accountContextReference,
        string $purpose,
        string $channel,
        string $reason,
        array $applicableScopeReferences = [],
    ): NotificationPreferenceEvaluation {
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Notification preference operation is unavailable.');
        }

        return DB::transaction(function () use ($actor, $accountContextReference, $purpose, $channel,
            $reason, $applicableScopeReferences): NotificationPreferenceEvaluation {
            SecurityChangeFence::acquire();
            $this->authority->verify('notification_preferences.read_own', $actor, [], [
                'recipient_account_reference' => $actor->value,
                'account_context_reference' => $accountContextReference,
                'purpose' => $purpose,
                'channel' => $channel,
            ], $reason);

            return $this->evaluator->evaluate(
                $actor->value,
                $accountContextReference,
                $purpose,
                $channel,
                $this->facts->currentForAccountContext($actor->value, $accountContextReference),
                $applicableScopeReferences,
            );
        }, 3);
    }

    public function changeOwn(CanonicalIdentifier $actor, NotificationPreferenceFact $fact, string $reason): int
    {
        if ($actor->value !== $fact->recipientAccountReference
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Notification preference operation is unavailable.');
        }

        return DB::transaction(function () use ($actor, $fact, $reason): int {
            SecurityChangeFence::acquire();
            $before = null;
            foreach ($this->facts->currentForAccountContext(
                $fact->recipientAccountReference,
                $fact->accountContextReference,
            ) as $current) {
                if ($current->scopeLevel === $fact->scopeLevel && $current->scopeReference === $fact->scopeReference) {
                    $before = ['value' => $current->value->value, 'evidence_reference' => $current->evidenceReference];
                    break;
                }
            }
            $after = ['value' => $fact->value->value, 'evidence_reference' => $fact->evidenceReference];
            $this->authority->verify('notification_preferences.change_own', $actor, $before ?? [], [
                'recipient_account_reference' => $fact->recipientAccountReference,
                'account_context_reference' => $fact->accountContextReference,
                'scope_level' => $fact->scopeLevel,
                'scope_reference' => $fact->scopeReference,
                ...$after,
            ], $reason);

            return $this->facts->append($fact, $actor, $reason);
        }, 3);
    }
}
