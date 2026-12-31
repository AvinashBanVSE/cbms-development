<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_payment_allocations
    ADD CONSTRAINT commercial_allocation_payment_invoice UNIQUE (payment_attempt_id, invoice_id),
    DROP CONSTRAINT commercial_payment_allocation_attempt_identity;
ALTER TABLE commercial_invoice_allocations_history
    DROP CONSTRAINT commercial_invoice_allocation_history_shape,
    ADD CONSTRAINT commercial_invoice_allocation_history_shape CHECK (
        state IN ('partially_paid','paid','past_due') AND jsonb_typeof(snapshot) = 'object' AND
        length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
    );
CREATE FUNCTION cbms_check_commercial_allocation() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    payment commercial_payment_attempts%ROWTYPE;
    target commercial_invoices%ROWTYPE;
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Commercial allocations are immutable'; END IF;
    SELECT * INTO STRICT payment FROM commercial_payment_attempts WHERE id = NEW.payment_attempt_id FOR UPDATE;
    SELECT * INTO STRICT target FROM commercial_invoices WHERE id = NEW.invoice_id FOR UPDATE;
    IF payment.state <> 'successful' OR target.state NOT IN ('open','past_due','partially_paid')
        OR payment.currency <> target.currency OR payment.context_reference <> target.context_reference
        OR NOT EXISTS (SELECT 1 FROM commercial_invoices WHERE id = payment.invoice_id
            AND commercial_account_reference = target.commercial_account_reference
            AND context_reference = target.context_reference AND currency = target.currency)
        OR NEW.amount_minor > payment.amount_minor - (SELECT COALESCE(sum(amount_minor),0)
            FROM commercial_payment_allocations WHERE payment_attempt_id = payment.id)
        OR NEW.amount_minor > target.total_minor - (SELECT COALESCE(sum(amount_minor),0)
            FROM commercial_payment_allocations WHERE invoice_id = target.id)
    THEN RAISE EXCEPTION 'Commercial allocation is unavailable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_allocation_integrity BEFORE INSERT OR UPDATE OR DELETE
    ON commercial_payment_allocations FOR EACH ROW EXECUTE FUNCTION cbms_check_commercial_allocation();
SQL);
    }

    public function down(): void
    {
        // Fail transactionally if restoring the old constraints would lose history.
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_payment_allocations
    ADD CONSTRAINT commercial_payment_allocation_attempt_identity UNIQUE (payment_attempt_id),
    DROP CONSTRAINT commercial_allocation_payment_invoice;
ALTER TABLE commercial_invoice_allocations_history
    DROP CONSTRAINT commercial_invoice_allocation_history_shape,
    ADD CONSTRAINT commercial_invoice_allocation_history_shape CHECK (
        state IN ('partially_paid','paid') AND jsonb_typeof(snapshot) = 'object' AND
        length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
    );
DROP TRIGGER commercial_allocation_integrity ON commercial_payment_allocations;
DROP FUNCTION cbms_check_commercial_allocation();
SQL);
    }
};
