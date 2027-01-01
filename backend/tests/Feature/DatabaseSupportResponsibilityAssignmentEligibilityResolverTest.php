<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Support\AuthorizedSupportResponsibilityCatalogueOperations;
use App\Application\Support\AuthorizedSupportResponsibilityOperations;
use App\Application\Support\DatabaseSupportResponsibilityAssignmentEligibilityResolver;
use App\Application\Support\SupportResponsibilityCatalogueLedger;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Application\Support\SupportResponsibilityLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseSupportResponsibilityAssignmentEligibilityResolverTest extends TestCase
{
    use DatabaseTransactions;

    public function test_current_provider_desk_and_queue_authorize_queue_only_assignment(): void
    {
        $provider = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $ledger = new SupportResponsibilityCatalogueLedger;
        $ledger->defineDesk(CanonicalIdentifier::generate(), 'desk-alpha', $provider, 0, true,
            CanonicalIdentifier::generate(), 'register provider desk');
        $ledger->defineQueue(CanonicalIdentifier::generate(), 'desk-alpha', 'queue-primary', 0, true,
            CanonicalIdentifier::generate(), 'register primary queue');

        $snapshot = [
            'record_type' => 'support_ticket', 'record_id' => $ticket->value,
            'revision' => 4, 'scope_reference' => 'organization-alpha',
            'current_provider_reference' => $provider->value,
        ];
        $evidence = DB::transaction(fn () => (new DatabaseSupportResponsibilityAssignmentEligibilityResolver)
            ->resolve($snapshot, 'desk-alpha', 'queue-primary', null));

        self::assertTrue($evidence->matches($snapshot, 'desk-alpha', 'queue-primary', null));
        self::assertStringStartsWith('support-assignment-eligibility.sha256:', $evidence->evidenceReference);
    }

    public function test_assignment_rejects_different_provider_retired_desk_and_retired_queue(): void
    {
        $provider = CanonicalIdentifier::generate();
        $otherProvider = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $ledger = new SupportResponsibilityCatalogueLedger;
        $ledger->defineDesk(CanonicalIdentifier::generate(), 'desk-alpha', $provider, 0, true,
            CanonicalIdentifier::generate(), 'register provider desk');
        $ledger->defineQueue(CanonicalIdentifier::generate(), 'desk-alpha', 'queue-primary', 0, true,
            CanonicalIdentifier::generate(), 'register primary queue');
        $resolver = new DatabaseSupportResponsibilityAssignmentEligibilityResolver;
        $snapshot = ['record_type' => 'support_ticket', 'record_id' => $ticket->value,
            'revision' => 1, 'scope_reference' => 'organization-alpha',
            'current_provider_reference' => $otherProvider->value];

        try {
            DB::transaction(fn () => $resolver->resolve($snapshot, 'desk-alpha', 'queue-primary', null));
            self::fail('A desk outside the ticket current provider was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support desk, queue or agent eligibility authority is unavailable.', $exception->getMessage());
        }

        $ledger->defineQueue(CanonicalIdentifier::generate(), 'desk-alpha', 'queue-primary', 1, false,
            CanonicalIdentifier::generate(), 'retire primary queue');
        $snapshot['current_provider_reference'] = $provider->value;
        try {
            DB::transaction(fn () => $resolver->resolve($snapshot, 'desk-alpha', 'queue-primary', null));
            self::fail('A retired queue was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support desk, queue or agent eligibility authority is unavailable.', $exception->getMessage());
        }

        $ledger->defineDesk(CanonicalIdentifier::generate(), 'desk-alpha', $provider, 1, false,
            CanonicalIdentifier::generate(), 'retire provider desk');
        $ledger->defineQueue(CanonicalIdentifier::generate(), 'desk-alpha', 'queue-primary', 2, true,
            CanonicalIdentifier::generate(), 'restore queue for retired desk test');
        try {
            DB::transaction(fn () => $resolver->resolve($snapshot, 'desk-alpha', 'queue-primary', null));
            self::fail('A queue under a retired desk was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support desk, queue or agent eligibility authority is unavailable.', $exception->getMessage());
        }
    }

    public function test_agent_assignment_stays_denied_without_current_agent_authority_contract(): void
    {
        $provider = CanonicalIdentifier::generate();
        $ledger = new SupportResponsibilityCatalogueLedger;
        $ledger->defineDesk(CanonicalIdentifier::generate(), 'desk-alpha', $provider, 0, true,
            CanonicalIdentifier::generate(), 'register provider desk');
        $ledger->defineQueue(CanonicalIdentifier::generate(), 'desk-alpha', 'queue-primary', 0, true,
            CanonicalIdentifier::generate(), 'register primary queue');

        $this->expectExceptionMessage('Support desk, queue or agent eligibility authority is unavailable.');
        DB::transaction(fn () => (new DatabaseSupportResponsibilityAssignmentEligibilityResolver)->resolve([
            'record_type' => 'support_ticket', 'record_id' => CanonicalIdentifier::generate()->value,
            'revision' => 1, 'scope_reference' => 'organization-alpha',
            'current_provider_reference' => $provider->value,
        ], 'desk-alpha', 'queue-primary', 'agent-unverified'));
    }

    public function test_desk_version_replay_is_idempotent_and_conflicting_replay_is_rejected(): void
    {
        $provider = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $ledger = new SupportResponsibilityCatalogueLedger;
        $actor = CanonicalIdentifier::generate();
        self::assertSame(1, $ledger->defineDesk($version, 'desk-alpha', $provider, 0, true, $actor, 'register desk'));
        self::assertSame(1, $ledger->defineDesk($version, 'desk-alpha', $provider, 0, true, $actor, 'register desk'));

        $this->expectExceptionMessage('Support desk version identity conflicts.');
        $ledger->defineDesk($version, 'desk-alpha', $provider, 0, false, $actor, 'conflicting replay');
    }

    public function test_queue_version_replay_is_idempotent_and_stale_revisions_are_rejected(): void
    {
        $ledger = new SupportResponsibilityCatalogueLedger;
        $version = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        self::assertSame(1, $ledger->defineQueue(
            $version, 'desk-alpha', 'queue-primary', 0, true, $actor, 'register queue',
        ));
        self::assertSame(1, $ledger->defineQueue(
            $version, 'desk-alpha', 'queue-primary', 0, true, $actor, 'register queue',
        ));

        try {
            $ledger->defineQueue(
                $version, 'desk-alpha', 'queue-primary', 0, false, $actor, 'conflicting replay',
            );
            self::fail('A conflicting queue version replay was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support queue version identity conflicts.', $exception->getMessage());
        }

        $this->expectExceptionMessage('Support queue version is stale.');
        $ledger->defineQueue(
            CanonicalIdentifier::generate(), 'desk-alpha', 'queue-primary', 0, false, $actor, 'stale queue update',
        );
    }

    public function test_catalogue_operations_require_current_central_management_authority(): void
    {
        $authority = new class implements AuthorityChangeGuard
        {
            /** @var list<string> */
            public array $operations = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                if (! in_array($operation, ['support.service_desk.manage', 'support.service_queue.manage'], true)
                    || $actor === null
                    || DB::transactionLevel() < 2 || ($after['state'] ?? null) !== 'active') {
                    throw new InvalidArgumentException('Support desk authority binding is unavailable.');
                }
                $this->operations[] = $operation;
            }
        };
        $provider = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $operations = new AuthorizedSupportResponsibilityCatalogueOperations(
            new SupportResponsibilityCatalogueLedger,
            $authority,
        );
        $revision = $operations->defineDesk(CanonicalIdentifier::generate(), $provider, 'desk-authorized', 0,
            true, $actor, 'register authorized desk');
        $queueRevision = $operations->defineQueue(CanonicalIdentifier::generate(), 'desk-authorized',
            'queue-authorized', 0, true, $actor, 'register authorized queue');

        self::assertSame(1, $revision);
        self::assertSame(1, $queueRevision);
        self::assertSame(['support.service_desk.manage', 'support.service_queue.manage'], $authority->operations);
    }

    public function test_default_assignment_path_admits_only_a_current_queue_only_assignment(): void
    {
        $provider = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $catalogue = new SupportResponsibilityCatalogueLedger;
        $catalogue->defineDesk(CanonicalIdentifier::generate(), 'desk-alpha', $provider, 0, true,
            $actor, 'register provider desk');
        $catalogue->defineQueue(CanonicalIdentifier::generate(), 'desk-alpha', 'queue-primary', 0, true,
            $actor, 'register primary queue');

        $authority = new class implements AuthorityChangeGuard
        {
            public bool $verified = false;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                if ($operation !== 'support_responsibility.assign'
                    || ! str_starts_with((string) ($after['assignment_eligibility_evidence_reference'] ?? ''),
                        'support-assignment-eligibility.sha256:')) {
                    throw new InvalidArgumentException('Support assignment authorization evidence is unavailable.');
                }
                $this->verified = true;
            }
        };
        $tickets = new SupportTicketLedger;
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $operations = new AuthorizedSupportResponsibilityOperations(
            new SupportResponsibilityLedger,
            $tickets,
            $authority,
            new ExecutionTransaction($events),
        );

        $tickets->materializeSubmitted(
            $ticket, 'TKT-000061', 'question', 'Queue assignment ticket', 'Details.',
            'requester-61', 'account-61', 'organization-61', 'unit-61', $provider->value, $provider->value,
            'support-ticket-key-61', $actor, 'materialize queue assignment ticket',
        );
        $assigned = $operations->assign(
            CanonicalIdentifier::generate(), $ticket, 1, 'ASN-000061', 'desk-alpha', 'queue-primary', null,
            'support-assignment-key-61', $actor, 'assign current provider queue',
        );

        self::assertTrue($authority->verified);
        $responsibility = DB::table('support_ticket_responsibilities')
            ->where('ticket_id', $ticket->value)->whereNull('ended_at')->first();
        self::assertNotNull($responsibility);
        self::assertSame($assigned->value, $responsibility->id);
        self::assertStringStartsWith('support-assignment-eligibility.sha256:',
            $responsibility->assignment_eligibility_evidence_reference);
        $history = json_decode((string) DB::table('support_ticket_responsibility_history')
            ->where('responsibility_id', $assigned->value)->where('action', 'assigned')->value('snapshot'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame($responsibility->assignment_eligibility_evidence_reference,
            $history['assignment_eligibility_evidence_reference'] ?? null);
    }
}
