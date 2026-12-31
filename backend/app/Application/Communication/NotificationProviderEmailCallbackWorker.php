<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Authenticates provider input before entering the retryable evidence transaction. */
final readonly class NotificationProviderEmailCallbackWorker
{
    public function __construct(
        private ProviderAdapterRegistry $adapters,
        private NotificationDeliveryLedger $deliveries,
        private CanonicalIdentifier $systemActor,
    ) {}

    public function accept(
        string $providerIdentity,
        int $providerVersion,
        ProviderEmailCallbackRequest $request,
        string $reason,
    ): bool {
        $adapter = $this->adapters->requireEmailCallbackAdapter($providerIdentity, $providerVersion);
        $evidence = $adapter->authenticateAndInterpret($request);
        if ($adapter->identity() !== $providerIdentity || $adapter->version() !== $providerVersion
            || $evidence->connectionReference !== $request->connectionReference
            || $evidence->connectionVersion !== $request->connectionVersion
            || ! hash_equals(hash('sha256', $request->rawBody), $evidence->payloadSha256)) {
            throw new InvalidArgumentException('Provider Email callback authentication binding is unavailable.');
        }

        return DB::transaction(fn (): bool => $this->deliveries->recordAuthenticatedProviderCallback(
            $evidence, $this->systemActor, $reason,
        ), 3);
    }
}
