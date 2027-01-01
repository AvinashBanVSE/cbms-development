<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Resolves only current provider-owned desk and queue versions; agent authority remains a separate gate. */
final readonly class DatabaseSupportResponsibilityAssignmentEligibilityResolver implements
    SupportResponsibilityAssignmentEligibilityResolver
{
    public function resolve(
        array $ticketSnapshot,
        string $deskReference,
        string $queueReference,
        ?string $agentReference,
    ): SupportResponsibilityAssignmentEligibilityEvidence {
        if (DB::transactionLevel() < 1 || $agentReference !== null
            || ($ticketSnapshot['record_type'] ?? null) !== 'support_ticket'
            || ! is_string($ticketSnapshot['record_id'] ?? null)
            || ! is_string($ticketSnapshot['scope_reference'] ?? null)
            || ! is_string($ticketSnapshot['current_provider_reference'] ?? null)
            || ! is_int($ticketSnapshot['revision'] ?? null)) {
            throw new InvalidArgumentException('Support desk, queue or agent eligibility authority is unavailable.');
        }
        $this->reference($deskReference);
        $this->reference($queueReference);
        SecurityChangeFence::acquire();

        $desk = DB::table('support_service_desk_versions')->where('desk_reference', $deskReference)
            ->orderByDesc('revision')->sharedLock()->first();
        if ($desk === null || DatabaseRow::string($desk, 'state') !== 'active'
            || DatabaseRow::string($desk, 'provider_reference') !== $ticketSnapshot['current_provider_reference']) {
            throw new InvalidArgumentException('Support desk, queue or agent eligibility authority is unavailable.');
        }
        $queue = DB::table('support_service_queue_versions')->where('desk_reference', $deskReference)
            ->where('queue_reference', $queueReference)->orderByDesc('revision')->sharedLock()->first();
        if ($queue === null || DatabaseRow::string($queue, 'state') !== 'active') {
            throw new InvalidArgumentException('Support desk, queue or agent eligibility authority is unavailable.');
        }
        try {
            $ticket = CanonicalIdentifier::fromString($ticketSnapshot['record_id']);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Support desk, queue or agent eligibility authority is unavailable.', previous: $exception);
        }
        $evidence = 'support-assignment-eligibility.sha256:'.hash('sha256', implode("\0", [
            $ticket->value,
            (string) $ticketSnapshot['revision'],
            $ticketSnapshot['scope_reference'],
            $ticketSnapshot['current_provider_reference'],
            DatabaseRow::string($desk, 'id'),
            DatabaseRow::string($desk, 'desk_reference'),
            (string) DatabaseRow::integer($desk, 'revision'),
            DatabaseRow::string($queue, 'id'),
            DatabaseRow::string($queue, 'queue_reference'),
            (string) DatabaseRow::integer($queue, 'revision'),
        ]));

        return new SupportResponsibilityAssignmentEligibilityEvidence(
            $ticket,
            $ticketSnapshot['scope_reference'],
            $ticketSnapshot['current_provider_reference'],
            $deskReference,
            $queueReference,
            null,
            $evidence,
        );
    }

    private function reference(string $reference): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
            throw new InvalidArgumentException('Support responsibility reference is unavailable.');
        }
    }
}
