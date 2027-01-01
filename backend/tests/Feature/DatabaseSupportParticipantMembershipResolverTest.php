<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\DatabaseNotificationSupportRecordRecipientEligibilityReader;
use App\Application\Support\AuthorizedSupportParticipantOperations;
use App\Application\Support\DatabaseSupportParticipantMembershipResolver;
use App\Application\Support\SupportNotificationParticipantMembershipReader;
use App\Application\Support\SupportParticipantLedger;
use App\Application\Support\SupportResponsibilityLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseSupportParticipantMembershipResolverTest extends TestCase
{
    use DatabaseTransactions;

    public function test_current_provider_agent_assignment_and_provider_binding_produce_exact_evidence(): void
    {
        [$ticket, $account, $provider] = $this->assignedProviderAgent();
        $resolver = new DatabaseSupportParticipantMembershipResolver;

        $membership = $resolver->resolve(
            $ticket, $account->value, 'provider_agent', $provider->value, 'support.ticket',
        );

        self::assertTrue($membership->matches(
            $ticket, $account->value, 'provider_agent', $provider->value, 'support.ticket',
        ));
        self::assertStringStartsWith('support-membership.sha256:', $membership->membershipEvidenceReference);
    }

    public function test_current_customer_membership_is_bound_to_the_exact_organization_scope(): void
    {
        [$ticket, $account, $organization] = $this->customerTicket();
        $resolver = new DatabaseSupportParticipantMembershipResolver;

        $membership = $resolver->resolve(
            $ticket, $account->value, 'customer', $organization->value, 'support.ticket',
        );

        self::assertTrue($membership->matches(
            $ticket, $account->value, 'customer', $organization->value, 'support.ticket',
        ));
        self::assertStringStartsWith('support-membership.sha256:', $membership->membershipEvidenceReference);
        \App\Shared\Security\SecurityChangeFence::assertHeld();
    }

    public function test_current_customer_unit_association_is_bound_to_the_exact_unit_scope(): void
    {
        [$ticket, $account, $unit] = $this->customerTicket(true);

        $membership = (new DatabaseSupportParticipantMembershipResolver)->resolve(
            $ticket, $account->value, 'customer', $unit->value, 'support.ticket',
        );

        self::assertTrue($membership->matches(
            $ticket, $account->value, 'customer', $unit->value, 'support.ticket',
        ));
    }

    public function test_customer_membership_rejects_ticket_with_mismatched_organization_account_context(): void
    {
        [$ticket, $account, $unit] = $this->customerTicket(true);
        DB::table('support_tickets')->where('id', $ticket->value)
            ->update(['account_context_reference' => CanonicalIdentifier::generate()->value]);

        $this->expectExceptionMessage('Support participant membership evidence is unavailable.');
        (new DatabaseSupportParticipantMembershipResolver)->resolve(
            $ticket, $account->value, 'customer', $unit->value, 'support.ticket',
        );
    }

    public function test_suspended_customer_unit_cannot_establish_current_support_membership(): void
    {
        [$ticket, $account, $unit] = $this->customerTicket(true);
        DB::table('business_entities')->where('id', $unit->value)->update([
            'state' => 'Suspended', 'version' => 3, 'lifecycle_operation_id' => CanonicalIdentifier::generate()->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'suspend customer unit fixture',
            'lifecycle_effective_at' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC'),
        ]);

        $this->expectExceptionMessage('Support participant membership evidence is unavailable.');
        (new DatabaseSupportParticipantMembershipResolver)->resolve(
            $ticket, $account->value, 'customer', $unit->value, 'support.ticket',
        );
    }

    public function test_authorized_customer_participant_add_persists_exact_current_membership_evidence(): void
    {
        [$ticket, $account, $organization] = $this->customerTicket();
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;
            /** @var list<string> */
            public array $participants = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
                if ($operation !== 'support_participants.add'
                    || ($after['record_type'] ?? null) !== 'support_ticket_participant'
                    || ! is_string($after['participant_reference'] ?? null)) {
                    throw new InvalidArgumentException('Support participant authority binding unavailable.');
                }
                $this->participants[] = $after['participant_reference'];
                \App\Shared\Security\SecurityChangeFence::assertHeld();
            }
        };
        $participant = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        (new AuthorizedSupportParticipantOperations(
            new SupportParticipantLedger, new SupportTicketLedger, $guard,
        ))->add(
            $participant, $ticket, $account->value, 'customer', $organization->value,
            'support.ticket', 'normal', 'support-customer-membership-workflow', $actor,
            'grant eligible current customer participation',
        );

        self::assertSame(1, $guard->calls);
        self::assertSame([$account->value], $guard->participants);
        self::assertDatabaseHas('support_ticket_participants', [
            'id' => $participant->value, 'ticket_id' => $ticket->value,
            'participant_reference' => $account->value, 'participant_role' => 'customer',
            'scope_reference' => $organization->value, 'purpose' => 'support.ticket',
        ]);
        self::assertStringStartsWith('support-membership.sha256:', (string) DB::table('support_ticket_participants')
            ->where('id', $participant->value)->value('membership_evidence_reference'));
        $observingParticipantQuery = true;
        $fenceObservedAtParticipantQuery = false;
        DB::listen(static function (QueryExecuted $query) use (&$observingParticipantQuery, &$fenceObservedAtParticipantQuery): void {
            if ($observingParticipantQuery && str_contains($query->sql, 'support_ticket_participants')) {
                \App\Shared\Security\SecurityChangeFence::assertHeld();
                $fenceObservedAtParticipantQuery = true;
            }
        });
        $eligible = (new DatabaseNotificationSupportRecordRecipientEligibilityReader(
            new SupportNotificationParticipantMembershipReader(new DatabaseSupportParticipantMembershipResolver),
        ))->eligibleForRecord(
            $ticket->value, 'support.ticket', $ticket->value, 'support.ticket', 'current_authorized', null,
        );
        $observingParticipantQuery = false;
        self::assertTrue($fenceObservedAtParticipantQuery);
        self::assertCount(1, $eligible);
        self::assertSame($account->value, $eligible[0]->candidate->reference);
    }

    public function test_authorized_customer_unit_participant_add_persists_exact_current_membership_evidence(): void
    {
        [$ticket, $account, $unit] = $this->customerTicket(true);
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;
            /** @var list<string> */
            public array $scopes = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
                if ($operation !== 'support_participants.add'
                    || ($after['record_type'] ?? null) !== 'support_ticket_participant'
                    || ! is_string($after['scope_reference'] ?? null)) {
                    throw new InvalidArgumentException('Support unit participant authority binding unavailable.');
                }
                $this->scopes[] = $after['scope_reference'];
                \App\Shared\Security\SecurityChangeFence::assertHeld();
            }
        };
        $participant = CanonicalIdentifier::generate();

        (new AuthorizedSupportParticipantOperations(
            new SupportParticipantLedger, new SupportTicketLedger, $guard,
        ))->add(
            $participant, $ticket, $account->value, 'customer', $unit->value,
            'support.ticket', 'normal', 'support-customer-unit-membership-workflow', CanonicalIdentifier::generate(),
            'grant eligible customer unit participation',
        );

        self::assertSame(1, $guard->calls);
        self::assertSame([$unit->value], $guard->scopes);
        self::assertDatabaseHas('support_ticket_participants', [
            'id' => $participant->value, 'ticket_id' => $ticket->value,
            'participant_reference' => $account->value, 'participant_role' => 'customer',
            'scope_reference' => $unit->value, 'purpose' => 'support.ticket',
        ]);
        $eligible = (new DatabaseNotificationSupportRecordRecipientEligibilityReader(
            new SupportNotificationParticipantMembershipReader(new DatabaseSupportParticipantMembershipResolver),
        ))->eligibleForRecord(
            $ticket->value, 'support.ticket', $ticket->value, 'support.ticket', 'current_authorized', null,
        );
        self::assertCount(1, $eligible);
        self::assertSame($account->value, $eligible[0]->candidate->reference);
    }

    public function test_customer_membership_rejects_an_unbound_account_and_foreign_scope(): void
    {
        [$ticket, $account, $organization] = $this->customerTicket();
        $resolver = new DatabaseSupportParticipantMembershipResolver;
        foreach ([
            [CanonicalIdentifier::generate()->value, $organization->value],
            [$account->value, CanonicalIdentifier::generate()->value],
        ] as [$participant, $scope]) {
            try {
                $resolver->resolve($ticket, $participant, 'customer', $scope, 'support.ticket');
                self::fail('Unbound customer membership evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support participant membership evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_unassigned_account_wrong_provider_and_unsupported_role_are_rejected(): void
    {
        [$ticket, $account, $provider] = $this->assignedProviderAgent();
        $resolver = new DatabaseSupportParticipantMembershipResolver;

        foreach ([
            [$account->value, 'provider_agent', CanonicalIdentifier::generate()->value],
            [CanonicalIdentifier::generate()->value, 'provider_agent', $provider->value],
            [$account->value, 'customer', $provider->value],
        ] as [$participant, $role, $scope]) {
            try {
                $resolver->resolve($ticket, $participant, $role, $scope, 'support.ticket');
                self::fail('Nonmatching Support membership evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support participant membership evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_ended_current_responsibility_no_longer_authorizes_participation(): void
    {
        [$ticket, $account, $provider, $assignment] = $this->assignedProviderAgent();
        DB::table('support_ticket_responsibilities')->where('id', $assignment->value)->update([
            'ended_at' => CarbonImmutable::now('UTC'),
        ]);

        $this->expectExceptionMessage('Support participant membership evidence is unavailable.');
        (new DatabaseSupportParticipantMembershipResolver)->resolve(
            $ticket, $account->value, 'provider_agent', $provider->value, 'support.ticket',
        );
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CanonicalIdentifier,CanonicalIdentifier} */
    private function assignedProviderAgent(): array
    {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $createdAt = CarbonImmutable::now('UTC')->subMinutes(5);
        $activatedAt = CarbonImmutable::now('UTC')->subMinutes(3);
        $provider = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        $providerOperation = CanonicalIdentifier::generate();
        $accountOperation = CanonicalIdentifier::generate();

        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Synthetic support provider', 'legal_form' => 'Company',
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Synthetic support provider',
            'legal_identity_id' => $legal->value, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_entities')->insert([
            'id' => $provider->value, 'kind' => 'provider', 'parent_organization_id' => null,
            'professional_identity_id' => $professional->value, 'state' => 'Draft', 'version' => 1,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_entities')->where('id', $provider->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $providerOperation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate support provider fixture',
            'lifecycle_effective_at' => $activatedAt, 'updated_at' => $activatedAt,
        ]);
        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => $account->value.'@example.test',
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('provider_account_bindings')->insert([
            'user_id' => $account->value, 'provider_id' => $provider->value, 'created_at' => $createdAt,
        ]);
        DB::table('user_account_history')->insert([
            'operation_id' => $accountOperation->value, 'user_id' => $account->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'synthetic-test-owner', 'reason' => 'activate support agent fixture',
            'effective_at' => $activatedAt, 'recorded_at' => $activatedAt,
        ]);
        DB::table('user_masters')->where('id', $account->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $accountOperation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate support agent fixture',
            'lifecycle_at' => $activatedAt, 'updated_at' => $activatedAt,
        ]);

        $assignment = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ticket, $account, $provider, $actor, $assignment): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-'.strtoupper(substr(str_replace('-', '', $ticket->value), 0, 16)),
                'question', 'Synthetic support participant ticket', 'Synthetic test details.',
                $account->value, 'account-context-fixture', $provider->value, 'affected-entity-fixture',
                $provider->value, $provider->value, 'support-ticket-'.strtolower(substr($ticket->value, 0, 32)),
                $actor, 'create synthetic provider agent ticket',
            );
            (new SupportResponsibilityLedger)->assign(
                $assignment, $ticket, 1, 'support-assignment-'.strtolower(substr($assignment->value, 0, 32)),
                'provider-desk-fixture', 'provider-queue-fixture', $account->value,
                'assignment-eligibility.fixture',
                'support-assignment-key-'.strtolower(substr($assignment->value, 0, 32)), $actor,
                'assign synthetic provider agent',
            );
        });
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        return [$ticket, $account, $provider, $assignment];
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CanonicalIdentifier} */
    private function customerTicket(bool $unitScope = false): array
    {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $createdAt = CarbonImmutable::now('UTC')->subMinutes(5);
        $activeAt = CarbonImmutable::now('UTC')->subMinutes(3);
        $organization = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        $businessOperation = CanonicalIdentifier::generate();
        $accountOperation = CanonicalIdentifier::generate();
        $unit = $unitScope ? CanonicalIdentifier::generate() : $organization;
        $unitProfessional = $unitScope ? CanonicalIdentifier::generate() : null;

        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Synthetic support customer', 'legal_form' => 'Company',
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Synthetic support customer',
            'legal_identity_id' => $legal->value, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_entities')->insert([
            'id' => $organization->value, 'kind' => 'organization', 'parent_organization_id' => null,
            'professional_identity_id' => $professional->value, 'state' => 'Draft', 'version' => 1,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_entities')->where('id', $organization->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $businessOperation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate customer fixture',
            'lifecycle_effective_at' => $activeAt, 'updated_at' => $activeAt,
        ]);
        if ($unitScope && $unitProfessional !== null) {
            DB::table('business_professional_identities')->insert([
                'id' => $unitProfessional->value, 'trading_name' => 'Synthetic support customer unit',
                'legal_identity_id' => $legal->value, 'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
            DB::table('business_entities')->insert([
                'id' => $unit->value, 'kind' => 'shop', 'parent_organization_id' => $organization->value,
                'professional_identity_id' => $unitProfessional->value, 'state' => 'Draft', 'version' => 1,
                'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
            DB::table('business_entities')->where('id', $unit->value)->update([
                'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => CanonicalIdentifier::generate()->value,
                'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate customer unit fixture',
                'lifecycle_effective_at' => $activeAt, 'updated_at' => $activeAt,
            ]);
        }
        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => $account->value.'@example.test',
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('customer_account_bindings')->insert([
            'user_id' => $account->value, 'organization_id' => $organization->value, 'created_at' => $createdAt,
        ]);
        DB::table('user_account_history')->insert([
            'operation_id' => $accountOperation->value, 'user_id' => $account->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'synthetic-test-owner', 'reason' => 'activate customer fixture',
            'effective_at' => $activeAt, 'recorded_at' => $activeAt,
        ]);
        DB::table('user_masters')->where('id', $account->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $accountOperation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate customer fixture',
            'lifecycle_at' => $activeAt, 'updated_at' => $activeAt,
        ]);
        if ($unitScope) {
            $association = CanonicalIdentifier::generate();
            DB::table('user_business_associations')->insert([
                'id' => $association->value, 'user_id' => $account->value, 'unit_id' => $unit->value,
                'created_at' => $activeAt,
            ]);
            DB::table('user_business_association_history')->insert([
                'association_id' => $association->value, 'version' => 1, 'action' => 'establish',
                'actor_id' => $account->value, 'actor_context_id' => $organization->value,
                'reason' => 'establish synthetic customer unit fixture', 'recorded_at' => $activeAt,
            ]);
        }
        (new SupportTicketLedger)->materializeSubmitted(
            $ticket, 'TKT-'.strtoupper(substr(str_replace('-', '', $ticket->value), 0, 16)),
            'question', 'Synthetic customer participant ticket', 'Synthetic test details.',
            $account->value, $organization->value, $unit->value, $unit->value,
            'provider-fixture', 'provider-fixture', 'support-customer-ticket-'.strtolower(substr($ticket->value, 0, 32)),
            $actor, 'create synthetic customer participant ticket',
        );
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        return [$ticket, $account, $unit];
    }
}
