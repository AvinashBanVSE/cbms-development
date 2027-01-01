<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\FailClosedRecoveryNoticeProviderAccess;
use App\Application\Communication\ProviderAdapterCapability;
use App\Application\Communication\ProviderAdapterDefinition;
use App\Application\Communication\ProviderAdapterRegistry;
use App\Application\Communication\ProviderChannel;
use App\Application\Communication\ProviderEmailConnection;
use App\Application\Communication\ProviderEmailCredential;
use App\Application\Communication\ProviderEmailCredentialResolver;
use App\Application\Communication\ProviderEmailEvidenceAdapter;
use App\Application\Communication\ProviderEmailEvidenceConnection;
use App\Application\Communication\ProviderEmailEvidenceCredential;
use App\Application\Communication\ProviderEmailEvidenceInquiry;
use App\Application\Communication\ProviderEmailEvidenceResult;
use App\Application\Communication\ProviderEmailEvidenceState;
use App\Application\Communication\ProviderRouteSelectionCandidate;
use App\Application\Communication\RecoveryNoticeAttemptLedger;
use App\Application\Communication\RecoveryNoticeAttemptState;
use App\Application\Communication\RecoveryNoticeIntent;
use App\Application\Communication\RecoveryNoticeIntentResolver;
use App\Application\Communication\RecoveryNoticePurposeContract;
use App\Application\Communication\RecoveryNoticeSystemPrincipal;
use App\Application\Communication\RenderedMessage;
use App\Application\Communication\RecoveryNoticeProviderSender;
use App\Application\Communication\RecoveryNoticeProviderAccess;
use App\Application\Communication\RecoveryNoticeProviderWorker;
use App\Application\Communication\ZohoCpaasDataCenter;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

final class RecoveryNoticeProviderWorkerCompositionTest extends TestCase
{
    public function test_worker_is_composed_without_replacing_the_fail_closed_provider_boundary(): void
    {
        self::assertInstanceOf(RecoveryNoticeProviderWorker::class, app(RecoveryNoticeProviderWorker::class));
        self::assertInstanceOf(FailClosedRecoveryNoticeProviderAccess::class, app(RecoveryNoticeProviderAccess::class));
    }

    public function test_worker_rejects_provider_work_inside_an_owning_transaction(): void
    {
        $this->expectExceptionMessage('Provider work requires an independent commit.');

        DB::transaction(function (): void {
            app(RecoveryNoticeProviderWorker::class)->dispatch(
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
            );
        });
    }

    public function test_worker_rejects_evidence_reconciliation_inside_an_owning_transaction(): void
    {
        $this->expectExceptionMessage('Provider work requires an independent commit.');

        DB::transaction(function (): void {
            app(RecoveryNoticeProviderWorker::class)->reconcile(CanonicalIdentifier::generate());
        });
    }

    public function test_worker_applies_late_evidence_after_an_in_flight_reconciliation_closes_the_attempt(): void
    {
        $attempt = CanonicalIdentifier::generate();
        $connectionId = CanonicalIdentifier::generate();
        $inquiry = new ProviderEmailEvidenceInquiry('recovery-notice.'.$attempt->value, 'owner@example.test');
        $connection = new ProviderEmailEvidenceConnection('test.recovery_late_evidence', 1, $connectionId->value,
            7, 'credential.recovery.evidence', 2, ZohoCpaasDataCenter::India);
        $credential = new ProviderEmailEvidenceCredential('credential.recovery.evidence', 2, 'synthetic-token');
        $ledger = new class($inquiry, $connectionId->value) extends RecoveryNoticeAttemptLedger
        {
            public int $snapshots = 0;

            public bool $terminalRecheckAllowed = false;

            public ?ProviderEmailEvidenceResult $reconciled = null;

            public function __construct(private ProviderEmailEvidenceInquiry $inquiry, private string $connectionId) {}

            public function evidenceSnapshot(CanonicalIdentifier $attempt, bool $allowTerminalRecheck = false): array
            {
                $this->snapshots++;
                $this->terminalRecheckAllowed = $this->terminalRecheckAllowed || $allowTerminalRecheck;

                return [
                    'inquiry' => $this->inquiry,
                    'connection' => $this->connectionId,
                    'version' => 7,
                    'state' => $this->snapshots === 1
                        ? RecoveryNoticeAttemptState::AwaitingEvidence->value
                        : RecoveryNoticeAttemptState::Closed->value,
                ];
            }

            public function reconcile(CanonicalIdentifier $attempt, ProviderEmailEvidenceResult $result): void
            {
                $this->reconciled = $result;
            }
        };
        $adapter = new class implements ProviderEmailEvidenceAdapter
        {
            public function identity(): string { return 'test.recovery_late_evidence'; }

            public function version(): int { return 1; }

            public function inquire(ProviderEmailEvidenceInquiry $inquiry, ProviderEmailEvidenceConnection $connection,
                ProviderEmailEvidenceCredential $credential): ProviderEmailEvidenceResult
            {
                return new ProviderEmailEvidenceResult($inquiry->attemptReference,
                    ProviderEmailEvidenceState::ConfirmedDelivered, 'provider-confirmation-1');
            }
        };
        $adapters = new ProviderAdapterRegistry;
        $adapters->register(new ProviderAdapterDefinition('test.recovery_late_evidence', 1,
            [ProviderChannel::Email->value => [ProviderAdapterCapability::StatusInquiry]], emailEvidenceAdapter: $adapter));
        $access = new class($connection, $credential) implements RecoveryNoticeProviderAccess
        {
            public function __construct(private ProviderEmailEvidenceConnection $connection,
                private ProviderEmailEvidenceCredential $credential) {}

            public function sender(ProviderRouteSelectionCandidate $route): RecoveryNoticeProviderSender
            {
                throw new LogicException('Sender access is not part of evidence reconciliation.');
            }

            public function evidence(CanonicalIdentifier $attempt, string $connectionId, int $version): array
            {
                return ['connection' => $this->connection, 'credential' => $this->credential];
            }
        };
        $credentials = new class implements ProviderEmailCredentialResolver
        {
            public function resolve(ProviderEmailConnection $connection): ProviderEmailCredential
            {
                throw new LogicException('Submission credentials are not part of evidence reconciliation.');
            }
        };

        (new RecoveryNoticeProviderWorker($ledger, $adapters, $credentials, $access))->reconcile($attempt);

        self::assertSame(2, $ledger->snapshots);
        self::assertTrue($ledger->terminalRecheckAllowed);
        self::assertSame(ProviderEmailEvidenceState::ConfirmedDelivered, $ledger->reconciled?->state);
    }

    public function test_worker_closes_no_attempt_when_route_resolution_fails_before_provider_entry(): void
    {
        $this->expectExceptionMessage('Recovery Notice Attempt is unavailable.');

        app(RecoveryNoticeProviderWorker::class)->dispatch(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
        );
    }

    public function test_worker_cancels_still_prepared_attempt_when_preflight_fails_before_dispatch(): void
    {
        $attempt = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, RecoveryNoticePurposeContract::PURPOSE,
            'customer', CanonicalIdentifier::generate(), 1, 1, CanonicalIdentifier::generate(), 1,
            'credential.recovery.test', 1,
        );
        $resolver = new class($route) extends RecoveryNoticeIntentResolver
        {
            public function __construct(private ProviderRouteSelectionCandidate $route)
            {
                parent::__construct(new ProviderAdapterRegistry);
            }

            /** @return array{intent:RecoveryNoticeIntent,route:ProviderRouteSelectionCandidate} */
            public function resolveWithEligibleRoute(CanonicalIdentifier $intentId, CanonicalIdentifier $expectedAccount): array
            {
                $message = new RenderedMessage(RecoveryNoticePurposeContract::IDENTITY,
                    RecoveryNoticePurposeContract::VERSION, RecoveryNoticePurposeContract::CHANNEL,
                    RecoveryNoticePurposeContract::PURPOSE, RecoveryNoticePurposeContract::LANGUAGE,
                    'plain_text', RecoveryNoticePurposeContract::CONTENT);
                $principal = RecoveryNoticeSystemPrincipal::fromValidatedIntent(
                    RecoveryNoticePurposeContract::SOURCE_EVENT, 'customer', $this->route->contextId,
                    RecoveryNoticePurposeContract::VERSION, RecoveryNoticePurposeContract::PURPOSE,
                    $intentId, $expectedAccount,
                );

                return ['intent' => new RecoveryNoticeIntent($intentId->value, $expectedAccount->value,
                    CanonicalIdentifier::generate()->value, $intentId->value, $message, $principal), 'route' => $this->route];
            }
        };
        $ledger = new class extends RecoveryNoticeAttemptLedger
        {
            public int $cancelled = 0;

            public ?string $cancellationReason = null;

            public function cancelPreparedIfOpen(CanonicalIdentifier $attempt, string $reason = 'dispatch_not_started'): bool
            {
                $this->cancelled++;
                $this->cancellationReason = $reason;

                return true;
            }
        };
        $access = new class implements RecoveryNoticeProviderAccess
        {
            public function sender(ProviderRouteSelectionCandidate $route): RecoveryNoticeProviderSender
            {
                throw new InvalidArgumentException('Sender evidence unavailable.');
            }

            public function evidence(CanonicalIdentifier $attempt, string $connectionId, int $version): array
            {
                throw new LogicException('Evidence access is not part of dispatch preflight.');
            }
        };
        $credentials = new class implements ProviderEmailCredentialResolver
        {
            public function resolve(ProviderEmailConnection $connection): ProviderEmailCredential
            {
                throw new LogicException('Credential resolution must not follow failed sender evidence.');
            }
        };
        $worker = new RecoveryNoticeProviderWorker($ledger, new ProviderAdapterRegistry, $credentials, $access, $resolver);

        try {
            $worker->dispatch($attempt, CanonicalIdentifier::generate(), CanonicalIdentifier::generate());
            self::fail('A failed sender preflight was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Sender evidence unavailable.', $exception->getMessage());
        }

        self::assertSame(1, $ledger->cancelled);
        self::assertSame('dispatch_not_started', $ledger->cancellationReason);
    }

    public function test_worker_reconcile_requires_a_persisted_evidence_attempt(): void
    {
        $this->expectExceptionMessage('Recovery Notice Attempt is unavailable.');

        app(RecoveryNoticeProviderWorker::class)->reconcile(CanonicalIdentifier::generate());
    }
}
