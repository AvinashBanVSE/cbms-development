<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\AuthorizedSupportCustomerTicketRead;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportCustomerTicketReadTest extends TestCase
{
    use DatabaseTransactions;

    public function test_read_returns_only_the_customer_projection_after_exact_record_authorization(): void
    {
        $ticket = $this->ticket();
        $actor = CanonicalIdentifier::generate();
        $guard = new class implements AuthorityChangeGuard
        {
            /** @var array{operation:string,actor:?string,before:array<string,mixed>,after:array<string,mixed>,reason:string}|null */
            public ?array $call = null;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->call = compact('operation', 'before', 'after', 'reason') + ['actor' => $actor?->value];
            }
        };

        $projection = (new AuthorizedSupportCustomerTicketRead($guard))->read(
            $ticket, $actor, 'read own support ticket summary',
        );

        self::assertSame([
            'ticket_reference' => 'TKT-CUSTOMER-001', 'ticket_type' => 'question',
            'subject' => 'Synthetic support question', 'description' => 'Please advise about this synthetic fixture.',
            'state' => 'submitted', 'revision' => 1, 'customer_wait_action' => null,
        ], $projection);
        self::assertSame('support_tickets.read_customer_summary', $guard->call['operation']);
        self::assertSame($ticket->value, $guard->call['before']['record_id']);
        self::assertSame($actor->value, $guard->call['actor']);
        self::assertSame($projection, $guard->call['after']['customer_projection']);
        self::assertArrayNotHasKey('current_provider_reference', $projection);
        self::assertArrayNotHasKey('scope_reference', $projection);
        self::assertArrayNotHasKey('account_context_reference', $projection);
    }

    public function test_read_denial_discloses_no_projection_and_control_reasons_fail_before_authorization(): void
    {
        $ticket = $this->ticket();
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
                throw new InvalidArgumentException('Support ticket access denied.');
            }
        };
        $read = new AuthorizedSupportCustomerTicketRead($guard);

        foreach (["invalid\x01reason", "invalid\x1Breason", "invalid\x7Freason"] as $reason) {
            try {
                $read->read($ticket, CanonicalIdentifier::generate(), $reason);
                self::fail('A control character in a Support ticket read reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support ticket read is unavailable.', $exception->getMessage());
            }
        }
        self::assertSame(0, $guard->calls);

        $this->expectExceptionMessage('Support ticket access denied.');
        $read->read($ticket, CanonicalIdentifier::generate(), 'denied support ticket read');
    }

    public function test_missing_ticket_uses_a_concealed_error_without_calling_authorization(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
            }
        };

        try {
            (new AuthorizedSupportCustomerTicketRead($guard))->read(
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'read unavailable ticket',
            );
            self::fail('A missing Support ticket produced a customer projection.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $guard->calls);
    }

    private function ticket(): CanonicalIdentifier
    {
        $ticket = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ticket): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-CUSTOMER-001', 'question', 'Synthetic support question',
                'Please advise about this synthetic fixture.', CanonicalIdentifier::generate()->value,
                CanonicalIdentifier::generate()->value, CanonicalIdentifier::generate()->value,
                CanonicalIdentifier::generate()->value, CanonicalIdentifier::generate()->value,
                CanonicalIdentifier::generate()->value, 'read-customer-ticket-'.$ticket->value,
                CanonicalIdentifier::generate(), 'synthetic customer ticket fixture',
            );
        });

        return $ticket;
    }
}
