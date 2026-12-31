<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationSupportRecordRecipientEligibilityReader;
use App\Application\Communication\NotificationRecordRecipientEligibilityEvidence;
use App\Application\Communication\SupportParticipantNotificationMembershipEvidence;
use App\Application\Communication\SupportParticipantNotificationMembershipReader;
use App\Application\Support\SupportParticipantLedger;
use App\Application\Support\SupportNotificationParticipantMembershipReader;
use App\Application\Support\SupportParticipantMembershipEvidence;
use App\Application\Support\SupportParticipantMembershipResolver;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseNotificationSupportRecordRecipientEligibilityReaderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_current_ticket_participant_is_selected_only_with_exact_membership_evidence(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $participant = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ticket, $actor, $participant): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-000201', 'question', 'Recipient reader ticket', 'Details.',
                'requester-201', 'account-201', 'organization-201', 'unit-201', 'provider-201', 'provider-201',
                'recipient-reader-ticket-key-201', $actor, 'materialize recipient reader ticket',
            );
            (new SupportParticipantLedger)->add(
                $participant, $ticket, 'participant-201', 'customer', 'account-201', 'support.ticket',
                'recorded-membership-201', 'normal', 'recipient-reader-participant-key-201', $actor,
                'add current ticket participant',
            );
        });
        $membership = new class implements SupportParticipantNotificationMembershipReader
        {
            public function currentMembership(CanonicalIdentifier $ticket, string $participantReference,
                string $participantRole, string $scopeReference, string $purpose): ?SupportParticipantNotificationMembershipEvidence
            {
                return new SupportParticipantNotificationMembershipEvidence(
                    $ticket, $participantReference, $participantRole, $scopeReference, $purpose,
                    'current-membership-201',
                );
            }
        };
        $reader = new DatabaseNotificationSupportRecordRecipientEligibilityReader($membership);

        $evidence = $reader->eligibleForRecord($ticket->value, 'support.ticket', $ticket->value,
            'support.ticket', 'current_authorized', null);

        self::assertCount(1, $evidence);
        self::assertInstanceOf(NotificationRecordRecipientEligibilityEvidence::class, $evidence[0]);
        self::assertSame('participant-201', $evidence[0]->candidate->reference);
        self::assertSame($ticket->value, $evidence[0]->candidate->contextReference);
        self::assertStringStartsWith('notification-support-record.sha256:',
            $evidence[0]->recordBindingEvidenceReference);
    }

    public function test_other_records_event_time_membership_and_mismatched_authority_are_rejected(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ticket, $actor): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-000202', 'question', 'Recipient reader negative ticket', 'Details.',
                'requester-202', 'account-202', 'organization-202', 'unit-202', 'provider-202', 'provider-202',
                'recipient-reader-ticket-key-202', $actor, 'materialize negative recipient reader ticket',
            );
            (new SupportParticipantLedger)->add(
                CanonicalIdentifier::generate(), $ticket, 'participant-202', 'customer', 'account-202',
                'support.ticket', 'recorded-membership-202', 'normal', 'recipient-reader-participant-key-202',
                $actor, 'add negative ticket participant',
            );
        });
        $membership = new class implements SupportParticipantNotificationMembershipReader
        {
            public function currentMembership(CanonicalIdentifier $ticket, string $participantReference,
                string $participantRole, string $scopeReference, string $purpose): ?SupportParticipantNotificationMembershipEvidence
            {
                return new SupportParticipantNotificationMembershipEvidence(
                    $ticket, $participantReference, 'different-role', $scopeReference, $purpose,
                    'mismatched-current-membership',
                );
            }
        };
        $reader = new DatabaseNotificationSupportRecordRecipientEligibilityReader($membership);

        self::assertSame([], $reader->eligibleForRecord($ticket->value, 'support.ticket', $ticket->value,
            'support.ticket', 'event', CarbonImmutable::now()));
        self::assertSame([], $reader->eligibleForRecord($ticket->value, 'support.ticket', 'another-ticket',
            'support.ticket', 'current_authorized', null));
        self::assertSame([], $reader->eligibleForRecord($ticket->value, 'support.ticket', $ticket->value,
            'support.ticket', 'current_authorized', null));
        DB::table('support_ticket_participants')->where('ticket_id', $ticket->value)
            ->update(['membership_evidence_reference' => null]);
        self::assertSame([], $reader->eligibleForRecord($ticket->value, 'support.ticket', $ticket->value,
            'support.ticket', 'current_authorized', null));
    }

    public function test_support_membership_adapter_preserves_the_authoritative_fact_binding(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $authority = new class implements SupportParticipantMembershipResolver
        {
            public bool $mismatch = false;

            public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
                string $scopeReference, string $purpose): SupportParticipantMembershipEvidence
            {
                return new SupportParticipantMembershipEvidence(
                    $ticket, $participantReference, $this->mismatch ? 'other-role' : $participantRole,
                    $scopeReference, $purpose, 'authoritative-support-membership',
                );
            }
        };
        $adapter = new SupportNotificationParticipantMembershipReader($authority);

        self::assertSame('authoritative-support-membership', $adapter->currentMembership(
            $ticket, 'participant-203', 'customer', 'account-203', 'support.ticket',
        )?->membershipEvidenceReference);
        $authority->mismatch = true;
        self::assertNull($adapter->currentMembership(
            $ticket, 'participant-203', 'customer', 'account-203', 'support.ticket',
        ));
    }

    public function test_unsupported_major_incident_recipient_authority_is_not_silently_treated_as_empty(): void
    {
        $reader = new DatabaseNotificationSupportRecordRecipientEligibilityReader(
            new class implements SupportParticipantNotificationMembershipReader
            {
                public function currentMembership(CanonicalIdentifier $ticket, string $participantReference,
                    string $participantRole, string $scopeReference, string $purpose): ?SupportParticipantNotificationMembershipEvidence
                {
                    return null;
                }
            },
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Support record recipient authority is unavailable.');
        $reader->eligibleForRecord('incident-reference', 'support.major_incident', 'incident-reference',
            'support.communication', 'current_authorized', null);
    }
}
