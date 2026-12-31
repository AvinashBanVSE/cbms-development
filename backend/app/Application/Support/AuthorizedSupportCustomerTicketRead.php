<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Returns an exact ticket's customer-safe projection after current central authorization. */
final readonly class AuthorizedSupportCustomerTicketRead
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    /** @return array{ticket_reference:string,ticket_type:string,subject:string,description:string,state:string,revision:int,customer_wait_action:?string} */
    public function read(CanonicalIdentifier $ticket, CanonicalIdentifier $actor, string $reason): array
    {
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Support ticket read is unavailable.');
        }

        return DB::transaction(function () use ($ticket, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $row = DB::table('support_tickets')->where('id', $ticket->value)->lockForUpdate()->first([
                'id', 'ticket_reference', 'ticket_type', 'subject', 'description', 'requester_reference',
                'account_context_reference', 'scope_reference', 'affected_entity_reference',
                'original_provider_reference', 'current_provider_reference', 'state', 'revision',
                'customer_wait_action',
            ]);
            if ($row === null) {
                throw new InvalidArgumentException('Support ticket is unavailable.');
            }
            $record = [
                'record_family' => 'support', 'record_type' => 'support_ticket',
                'record_id' => DatabaseRow::string($row, 'id'),
                'requester_reference' => DatabaseRow::string($row, 'requester_reference'),
                'account_context_reference' => DatabaseRow::string($row, 'account_context_reference'),
                'scope_reference' => DatabaseRow::string($row, 'scope_reference'),
                'affected_entity_reference' => DatabaseRow::string($row, 'affected_entity_reference'),
                'original_provider_reference' => DatabaseRow::string($row, 'original_provider_reference'),
                'current_provider_reference' => DatabaseRow::string($row, 'current_provider_reference'),
                'state' => DatabaseRow::string($row, 'state'),
                'revision' => DatabaseRow::integer($row, 'revision'),
            ];
            $projection = [
                'ticket_reference' => DatabaseRow::string($row, 'ticket_reference'),
                'ticket_type' => DatabaseRow::string($row, 'ticket_type'),
                'subject' => DatabaseRow::string($row, 'subject'),
                'description' => DatabaseRow::string($row, 'description'),
                'state' => $record['state'],
                'revision' => $record['revision'],
                'customer_wait_action' => DatabaseRow::nullableString($row, 'customer_wait_action'),
            ];
            $this->authority->verify('support_tickets.read_customer_summary', $actor, $record, [
                ...$record, 'customer_projection' => $projection,
            ], $reason);

            return $projection;
        }, 3);
    }
}
