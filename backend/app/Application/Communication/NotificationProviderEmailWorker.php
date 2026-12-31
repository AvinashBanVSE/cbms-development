<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Generic provider boundary for the provider-neutral notification ledger.
 *
 * Message and sender resolution remain outside this worker. It revalidates the
 * selected recipient's current policy selection, endpoint and consent/preferences, then admits
 * only a fully bound non-secret envelope and an independently resolved
 * connection/credential pair. It never turns missing qualification into success.
 */
final readonly class NotificationProviderEmailWorker
{
    private NotificationProviderRouteDispatchAdmission $routes;

    private NotificationRecipientSelectionConsumerResolver $selectionConsumers;

    public function __construct(
        private NotificationDeliveryLedger $deliveries,
        private ProviderAdapterRegistry $adapters,
        private ProviderEmailCredentialResolver $credentials,
        private NotificationRecipientEndpointReader $endpoints,
        private NotificationRecipientDeliveryEligibilityService $eligibility,
        ?NotificationProviderRouteDispatchAdmission $routes = null,
        ?NotificationRecipientSelectionConsumerResolver $selectionConsumers = null,
    ) {
        $this->routes = $routes ?? new DatabaseNotificationProviderRouteDispatchAdmission($adapters);
        $this->selectionConsumers = $selectionConsumers ?? new DatabaseNotificationRecipientSelectionConsumerResolver;
    }

    public function dispatch(
        CanonicalIdentifier $attempt,
        int $expectedAttemptRevision,
        int $expectedDeliveryRevision,
        CanonicalIdentifier $worker,
        NotificationProviderEmailDispatchInput $input,
        ProviderEmailConnection $connection,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $this->requireIndependentCommit();

        DB::transaction(function () use ($attempt, $expectedAttemptRevision, $expectedDeliveryRevision,
            $worker, $input, $connection, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $snapshot = $this->deliveries->providerDispatchSnapshot(
                $attempt,
                $expectedAttemptRevision,
                $expectedDeliveryRevision,
                $worker,
            );
            $this->assertExactBinding($snapshot, $input, $connection);
            $this->routes->assertCurrent($snapshot + [
                'adapter_identity' => $connection->adapterIdentity,
                'adapter_version' => $connection->adapterVersion,
            ], $input->submission);
            $this->assertCurrentEligibility($snapshot, $input);
            $this->deliveries->bindRecipientEndpoint(
                $attempt,
                $expectedAttemptRevision,
                $expectedDeliveryRevision,
                $worker,
                $input->recipientReference,
                $input->recipientEndpointReference,
                $actor,
                $reason,
            );
        }, 3);
        $snapshot = DB::transaction(fn (): array => $this->deliveries->providerDispatchSnapshot(
            $attempt,
            $expectedAttemptRevision,
            $expectedDeliveryRevision,
            $worker,
        ));
        if ($snapshot['recipient_endpoint_reference'] !== $input->recipientEndpointReference) {
            throw new InvalidArgumentException('Notification provider endpoint binding is unavailable or stale.');
        }
        $credential = $this->credentials->resolve($connection);
        if ($credential->reference !== $snapshot['credential_reference']
            || $credential->generation !== $snapshot['credential_generation']) {
            throw new InvalidArgumentException('Notification provider credential binding is unavailable or stale.');
        }
        $adapter = $this->adapters->requireEmailAdapter(
            $connection->adapterIdentity,
            $connection->adapterVersion,
        );

        // Credential and adapter resolution may take time. Re-read all mutable
        // recipient facts under the security fence immediately before the
        // external call so a withdrawal, preference change or endpoint change
        // during setup cannot authorize a stale dispatch.
        DB::transaction(function () use ($attempt, $expectedAttemptRevision, $expectedDeliveryRevision,
            $worker, $input, $connection): void {
            SecurityChangeFence::acquire();
            $snapshot = $this->deliveries->providerDispatchSnapshot(
                $attempt,
                $expectedAttemptRevision,
                $expectedDeliveryRevision,
                $worker,
            );
            $this->assertExactBinding($snapshot, $input, $connection);
            $this->routes->assertCurrent($snapshot + [
                'adapter_identity' => $connection->adapterIdentity,
                'adapter_version' => $connection->adapterVersion,
            ], $input->submission);
            $this->assertCurrentEligibility($snapshot, $input);
            if ($snapshot['recipient_endpoint_reference'] !== $input->recipientEndpointReference) {
                throw new InvalidArgumentException('Notification provider endpoint binding is unavailable or stale.');
            }
        }, 3);

        try {
            $result = $adapter->submit($input->submission, $connection, $credential);
        } catch (Throwable) {
            // A transport exception may happen after provider acceptance. The
            // outcome is therefore unknown and must be reconciled, never retried
            // implicitly by this worker.
            $result = new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::OutcomeUnknown);
        }
        $observedAt = CarbonImmutable::now('UTC');

        DB::transaction(function () use ($input, $result, $observedAt, $actor, $reason): void {
            $this->deliveries->recordProviderEmailSubmission(
                $input->submission->attemptReference,
                $result,
                $observedAt,
                $actor,
                $reason,
            );
        });
    }

    /**
     * @param  array{attempt_reference:string,idempotency_key:string,delivery_id:string,channel:string,purpose:string,recipient_reference:string,recipient_consumer_reference:?string,source_occurrence_id:?string,policy_version_id:?string,route_reference:string,route_version:int,route_context_kind:string,route_context_id:string,connection_reference:string,connection_version:int,credential_reference:string,credential_generation:int,sender_identity_reference:string}  $snapshot
     */
    private function assertExactBinding(
        array $snapshot,
        NotificationProviderEmailDispatchInput $input,
        ProviderEmailConnection $connection,
    ): void {
        if ($snapshot['channel'] !== ProviderChannel::Email->value
            || $snapshot['attempt_reference'] !== $input->submission->attemptReference
            || $snapshot['idempotency_key'] !== $input->submission->idempotencyKey
            || $snapshot['recipient_reference'] !== $input->recipientReference
            || $snapshot['route_reference'] !== $input->routeReference
            || $snapshot['route_version'] !== $input->routeVersion
            || $snapshot['sender_identity_reference'] !== $input->senderIdentityReference
            || $snapshot['connection_reference'] !== $connection->connectionId
            || $snapshot['connection_version'] !== $connection->configurationVersion
            || $snapshot['credential_reference'] !== $connection->credentialReference
            || $snapshot['credential_generation'] !== $connection->credentialGeneration
        ) {
            throw new InvalidArgumentException('Notification provider dispatch binding is unavailable or stale.');
        }
    }

    private function requireIndependentCommit(): void
    {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Provider work requires an independent commit.');
        }
    }

    /**
     * @param array{
     *     purpose:string,route_context_id:string,sender_identity_reference:string,recipient_context_kind:string,
     *     recipient_context_reference:string,recipient_eligibility_evidence_reference:string,
     *     recipient_reference:string,recipient_consumer_reference:?string,source_occurrence_id:?string,policy_version_id:?string
     * } $snapshot
     */
    private function assertCurrentEligibility(array $snapshot, NotificationProviderEmailDispatchInput $input): void
    {
        $consentScope = $input->deliveryEligibility->consentScope;
        if ($consentScope->purpose !== $snapshot['purpose']
            || $consentScope->senderIdentityReference !== $snapshot['sender_identity_reference']
            || $consentScope->businessContextReference !== $snapshot['route_context_id']
            || $input->recipientCandidate->context !== $snapshot['recipient_context_kind']
            || $input->recipientCandidate->contextReference !== $snapshot['recipient_context_reference']
            || $input->recipientCandidate->eligibilityEvidenceReference !== $snapshot['recipient_eligibility_evidence_reference']) {
            throw new InvalidArgumentException('Notification provider recipient eligibility scope is unavailable or stale.');
        }
        if ($snapshot['recipient_consumer_reference'] !== null) {
            if ($snapshot['source_occurrence_id'] === null || $snapshot['policy_version_id'] === null) {
                throw new InvalidArgumentException('Notification recipient selection revalidation is unavailable.');
            }
            $this->selectionConsumers->forConsumer($snapshot['recipient_consumer_reference'])
                ->assertRecipientStillSelected(
                    CanonicalIdentifier::fromString($snapshot['source_occurrence_id']),
                    CanonicalIdentifier::fromString($snapshot['policy_version_id']),
                    $snapshot['recipient_reference'],
                    $snapshot['recipient_context_kind'],
                    $snapshot['recipient_context_reference'],
                    $snapshot['recipient_eligibility_evidence_reference'],
                );
        }
        $currentEndpoint = $this->endpoints->verifiedEmailFor($input->recipientCandidate);
        if ($currentEndpoint === null
            || $currentEndpoint->endpointReference !== $input->recipientEndpointReference
            || $currentEndpoint->destination !== $input->submission->recipientAddress) {
            throw new InvalidArgumentException('Notification provider recipient endpoint is unavailable or stale.');
        }
        $eligibility = $this->eligibility->assess(new NotificationRecipientDeliveryEligibilityRequest(
            $input->recipientCandidate,
            $consentScope,
            $input->deliveryEligibility->applicablePreferenceScopeReferences,
            CarbonImmutable::now('UTC'),
        ));
        if (! $eligibility->eligible) {
            throw new InvalidArgumentException('Notification provider recipient is not currently eligible for delivery.');
        }
    }
}
