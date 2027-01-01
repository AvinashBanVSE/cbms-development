<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Execution\EventRegistry;

/** Registers secret-free contracts for persisted commercial lifecycle outcomes. */
final class CommercialEventContracts
{
    public const INVOICE_ISSUED = 'commercial.invoice_issued';

    public const PAYMENT_SUCCESSFUL = 'commercial.payment_successful';

    public const PAYMENT_ALLOCATED = 'commercial.payment_allocated';

    public const PAYMENT_REVERSED = 'commercial.payment_reversed';

    public const REFUND_SUCCESSFUL = 'commercial.refund_successful';

    public const CHARGEBACK_SUCCESSFUL = 'commercial.chargeback_successful';

    public const PAYOUT_SUCCESSFUL = 'commercial.payout_successful';

    public const ORDER_COMPLETED = 'commercial.order_completed';

    public const LEDGER_JOURNAL_POSTED = 'commercial.ledger_journal_posted';

    public const SUBSCRIPTION_ACTIVATED = 'commercial.subscription_activated';

    public const SUBSCRIPTION_EXPIRED = 'commercial.subscription_expired';

    public const PURCHASED_ADDON_ACTIVATED = 'commercial.purchased_addon_activated';

    public static function register(EventRegistry $events): void
    {
        $events->register(self::INVOICE_ISSUED, 'commercial', [
            'invoice_id' => 'uuidv7', 'commercial_account_reference' => 'non_empty_string',
        ]);
        $events->register(self::PAYMENT_SUCCESSFUL, 'commercial', [
            'payment_id' => 'uuidv7', 'attempt_id' => 'uuidv7', 'invoice_id' => 'uuidv7',
        ]);
        $events->register(self::PAYMENT_ALLOCATED, 'commercial', [
            'allocation_id' => 'uuidv7', 'payment_id' => 'uuidv7', 'attempt_id' => 'uuidv7', 'invoice_id' => 'uuidv7',
        ]);
        $events->register(self::PAYMENT_REVERSED, 'commercial', [
            'payment_id' => 'uuidv7', 'execution_id' => 'uuidv7',
            'execution_kind' => ['refund', 'chargeback'],
        ]);
        $events->register(self::REFUND_SUCCESSFUL, 'commercial', [
            'refund_execution_id' => 'uuidv7', 'payment_id' => 'uuidv7',
        ]);
        $events->register(self::CHARGEBACK_SUCCESSFUL, 'commercial', [
            'chargeback_execution_id' => 'uuidv7', 'payment_id' => 'uuidv7',
        ]);
        $events->register(self::PAYOUT_SUCCESSFUL, 'commercial', ['payout_id' => 'uuidv7']);
        $events->register(self::ORDER_COMPLETED, 'commercial', [
            'order_id' => 'uuidv7', 'operation_reference' => 'non_empty_string',
            'result_reference' => 'non_empty_string',
        ]);
        $events->register(self::LEDGER_JOURNAL_POSTED, 'commercial', [
            'journal_id' => 'uuidv7', 'source_event_reference' => 'non_empty_string',
        ]);
        $events->register(self::SUBSCRIPTION_ACTIVATED, 'commercial', [
            'subscription_id' => 'uuidv7', 'commercial_account_reference' => 'non_empty_string',
        ]);
        $events->register(self::SUBSCRIPTION_EXPIRED, 'commercial', [
            'subscription_id' => 'uuidv7', 'commercial_account_reference' => 'non_empty_string',
        ]);
        $events->register(self::PURCHASED_ADDON_ACTIVATED, 'commercial', [
            'addon_id' => 'uuidv7', 'commercial_account_reference' => 'non_empty_string',
        ]);
    }
}
