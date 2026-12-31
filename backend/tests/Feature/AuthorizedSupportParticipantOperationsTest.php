<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\AuthorizedSupportParticipantOperations;
use App\Application\Support\SupportParticipantMembershipEvidence;
use App\Application\Support\SupportParticipantMembershipResolver;
use App\Application\Support\SupportParticipantLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportParticipantOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_participant_grant_and_read_use_central_authority(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            /** @var list<string> */
            public array $operations = [];
            /** @var list<array<string,mixed>> */
            public array $afterFacts = [];
            /** @var list<bool> */
            public array $fenceHeld = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->fenceHeld[] = true;
                $this->operations[] = $operation;
                $this->afterFacts[] = $after;
                if (($after['record_family'] ?? null) !== 'support'
                    || ($after['record_type'] ?? null) !== 'support_ticket_participant'
                    || ($after['participant_reference'] ?? null) === null) {
                    throw new InvalidArgumentException('Support participant binding unavailable.');
                }
            }
        };
        $tickets = new SupportTicketLedger;
        $operations = new AuthorizedSupportParticipantOperations(
            new SupportParticipantLedger, $tickets, $guard,
            new class implements SupportParticipantMembershipResolver
            {
                public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
                    string $scopeReference, string $purpose): SupportParticipantMembershipEvidence
                {
                    return new SupportParticipantMembershipEvidence(
                        $ticket, $participantReference, $participantRole, $scopeReference, $purpose, 'synthetic-membership:102',
                    );
                }
            },
        );
        $ticket = CanonicalIdentifier::generate();
        $participant = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $operations, $ticket, $participant, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000102', 'question', 'Authorized participant ticket', 'Details.',
                'requester-102', 'account-102', 'organization-102', 'unit-102', 'provider-102', 'provider-102',
                'support-ticket-key-102', $actor, 'materialize authorized participant ticket',
            );
            $operations->add(
                $participant, $ticket, 'participant-102', 'customer', 'account-102',
                'support.ticket', 'normal', 'support-participant-key-102', $actor, 'grant authorized participant',
            );
            $operations->assertCurrent(
                $participant, $ticket, 'participant-102', 'support.ticket', $actor, 'read authorized participant',
            );
        });

        self::assertSame(['support_participants.add', 'support_participants.read'], $guard->operations);
        self::assertSame([true, true], $guard->fenceHeld);
        self::assertSame('synthetic-membership:102', $guard->afterFacts[1]['current_membership_evidence_reference']);

        DB::table('support_ticket_participants')->where('id', $participant->value)
            ->update(['membership_evidence_reference' => null]);
        try {
            $operations->assertCurrent(
                $participant, $ticket, 'participant-102', 'support.ticket', $actor,
                'reject participant without grant evidence',
            );
            self::fail('A participant without its original membership evidence remained readable.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support participant membership evidence is unavailable.', $exception->getMessage());
        }
        self::assertSame(['support_participants.add', 'support_participants.read'], $guard->operations);
    }

    public function test_unsupported_customer_membership_source_fails_closed_before_authorization_or_write(): void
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
        $ticket = CanonicalIdentifier::generate();

        $this->expectExceptionMessage('Support participant membership evidence is unavailable.');

        (new AuthorizedSupportParticipantOperations(new SupportParticipantLedger, new SupportTicketLedger, $guard))
            ->add(CanonicalIdentifier::generate(), $ticket, 'participant-1', 'customer', 'account-1',
                'support.ticket', 'normal', 'participant-key-1', CanonicalIdentifier::generate(), 'add participant');
    }

    public function test_mismatched_membership_evidence_is_rejected_before_authorization(): void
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
        $resolver = new class implements SupportParticipantMembershipResolver
        {
            public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
                string $scopeReference, string $purpose): SupportParticipantMembershipEvidence
            {
                return new SupportParticipantMembershipEvidence(
                    CanonicalIdentifier::generate(), $participantReference, $participantRole,
                    $scopeReference, $purpose, 'synthetic-membership:wrong-ticket',
                );
            }
        };

        try {
            (new AuthorizedSupportParticipantOperations(
                new SupportParticipantLedger, new SupportTicketLedger, $guard, $resolver,
            ))->add(CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'participant-1', 'customer',
                'account-1', 'support.ticket', 'normal', 'participant-key-2', CanonicalIdentifier::generate(), 'add participant');
            self::fail('Mismatched membership evidence should be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support participant membership evidence is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, $guard->calls);
    }

    public function test_revoke_and_current_read_open_their_own_serialized_transactions(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            /** @var list<int> */
            public array $transactionLevels = [];
            /** @var list<bool> */
            public array $fenceHeld = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->transactionLevels[] = DB::transactionLevel();
                SecurityChangeFence::assertHeld();
                $this->fenceHeld[] = true;
            }
        };
        $tickets = new SupportTicketLedger;
        $participants = new SupportParticipantLedger;
        $ticket = CanonicalIdentifier::generate();
        $participant = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $participants, $ticket, $participant, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000103', 'question', 'Participant transaction ticket', 'Details.',
                'requester-103', 'account-103', 'organization-103', 'unit-103', 'provider-103', 'provider-103',
                'support-ticket-key-103', $actor, 'materialize participant transaction ticket',
            );
            $participants->add(
                $participant, $ticket, 'participant-103', 'customer', 'account-103', 'support.ticket',
                'synthetic-membership:103', 'normal', 'support-participant-key-103', $actor,
                'grant participant for transaction test',
            );
        });
        $operations = new AuthorizedSupportParticipantOperations(
            $participants, $tickets, $guard,
            new class implements SupportParticipantMembershipResolver
            {
                public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
                    string $scopeReference, string $purpose): SupportParticipantMembershipEvidence
                {
                    return new SupportParticipantMembershipEvidence(
                        $ticket, $participantReference, $participantRole, $scopeReference, $purpose,
                        'synthetic-current-membership:103',
                    );
                }
            },
        );

        self::assertSame('participant-103', $operations->assertCurrent(
            $participant, $ticket, 'participant-103', 'support.ticket', $actor, 'read current participant record',
        )['participant_reference']);
        self::assertSame(2, $operations->revoke($participant, 1, $actor, 'revoke participant transaction test'));
        self::assertSame([2, 2], $guard->transactionLevels);
        self::assertSame([true, true], $guard->fenceHeld);
    }

    public function test_current_read_is_fenced_when_authoritative_membership_is_lost(): void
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
        $tickets = new SupportTicketLedger;
        $participants = new SupportParticipantLedger;
        $ticket = CanonicalIdentifier::generate();
        $participant = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($tickets, $participants, $ticket, $participant, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000104', 'question', 'Participant authority ticket', 'Details.',
                'requester-104', 'account-104', 'organization-104', 'unit-104', 'provider-104', 'provider-104',
                'support-ticket-key-104', $actor, 'materialize participant authority ticket',
            );
            $participants->add(
                $participant, $ticket, 'participant-104', 'customer', 'account-104', 'support.ticket',
                'synthetic-membership:104', 'normal', 'support-participant-key-104', $actor,
                'grant participant for authority test',
            );
        });
        $lostAuthority = new class implements SupportParticipantMembershipResolver
        {
            public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
                string $scopeReference, string $purpose): SupportParticipantMembershipEvidence
            {
                throw new InvalidArgumentException('Current participant membership is unavailable.');
            }
        };

        $this->expectExceptionMessage('Current participant membership is unavailable.');
        (new AuthorizedSupportParticipantOperations($participants, $tickets, $guard, $lostAuthority))
            ->assertCurrent($participant, $ticket, 'participant-104', 'support.ticket', $actor,
                'read participant after membership loss');
    }
}
