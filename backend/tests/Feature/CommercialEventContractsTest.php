<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialEventContracts;
use App\Application\Execution\EventRegistry;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use Tests\TestCase;

final class CommercialEventContractsTest extends TestCase
{
    public function test_application_event_registry_contains_exact_commercial_lifecycle_payloads(): void
    {
        $events = app(EventRegistry::class);
        $id = CanonicalIdentifier::generate()->value;
        $account = 'commercial-account:event-contract-test';
        $contracts = [
            CommercialEventContracts::INVOICE_ISSUED => [
                'invoice_id' => $id, 'commercial_account_reference' => $account,
            ],
            CommercialEventContracts::PAYMENT_SUCCESSFUL => [
                'payment_id' => $id, 'attempt_id' => $id, 'invoice_id' => $id,
            ],
            CommercialEventContracts::PAYMENT_ALLOCATED => [
                'allocation_id' => $id, 'payment_id' => $id, 'attempt_id' => $id, 'invoice_id' => $id,
            ],
            CommercialEventContracts::PAYMENT_REVERSED => [
                'payment_id' => $id, 'execution_id' => $id, 'execution_kind' => 'refund',
            ],
            CommercialEventContracts::REFUND_SUCCESSFUL => [
                'refund_execution_id' => $id, 'payment_id' => $id,
            ],
            CommercialEventContracts::CHARGEBACK_SUCCESSFUL => [
                'chargeback_execution_id' => $id, 'payment_id' => $id,
            ],
            CommercialEventContracts::PAYOUT_SUCCESSFUL => ['payout_id' => $id],
            CommercialEventContracts::ORDER_COMPLETED => [
                'order_id' => $id, 'operation_reference' => 'subscription.cancellation',
                'result_reference' => $id,
            ],
            CommercialEventContracts::LEDGER_JOURNAL_POSTED => [
                'journal_id' => $id, 'source_event_reference' => 'payment:source-event',
            ],
            CommercialEventContracts::SUBSCRIPTION_ACTIVATED => [
                'subscription_id' => $id, 'commercial_account_reference' => $account,
            ],
            CommercialEventContracts::SUBSCRIPTION_EXPIRED => [
                'subscription_id' => $id, 'commercial_account_reference' => $account,
            ],
            CommercialEventContracts::PURCHASED_ADDON_ACTIVATED => [
                'addon_id' => $id, 'commercial_account_reference' => $account,
            ],
        ];

        foreach ($contracts as $event => $payload) {
            self::assertSame('commercial', $events->owner($event));
            $events->assertPayload($event, $payload);
        }
    }

    public function test_payment_event_rejects_missing_and_invalid_identity_fields(): void
    {
        $events = app(EventRegistry::class);
        $id = CanonicalIdentifier::generate()->value;

        foreach ([
            [CommercialEventContracts::PAYMENT_SUCCESSFUL, ['payment_id' => $id, 'attempt_id' => $id]],
            [CommercialEventContracts::PAYMENT_SUCCESSFUL,
                ['payment_id' => 'not-an-id', 'attempt_id' => $id, 'invoice_id' => $id]],
            [CommercialEventContracts::PAYMENT_ALLOCATED, [
                'allocation_id' => $id, 'payment_id' => $id, 'attempt_id' => $id,
            ]],
            [CommercialEventContracts::PAYMENT_ALLOCATED, [
                'allocation_id' => 'not-an-id', 'payment_id' => $id, 'attempt_id' => $id, 'invoice_id' => $id,
            ]],
        ] as [$event, $payload]) {
            try {
                $events->assertPayload($event, $payload);
                self::fail('Invalid commercial payment event payload was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Event payload is unavailable.', $exception->getMessage());
            }
        }
    }
}
