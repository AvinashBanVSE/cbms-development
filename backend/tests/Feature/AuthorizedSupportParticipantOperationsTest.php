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

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->operations[] = $operation;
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
    }

    public function test_missing_production_membership_authority_fails_closed_before_authorization_or_write(): void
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

        $this->expectExceptionMessage('Support participant membership authority is unavailable.');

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
}
