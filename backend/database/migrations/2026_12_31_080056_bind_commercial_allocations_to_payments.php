<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE commercial_payment_allocations ADD COLUMN payment_id uuid NULL');
        DB::unprepared(<<<'SQL'
UPDATE commercial_payment_allocations AS allocations
SET payment_id = payments.id
FROM commercial_payments AS payments
WHERE payments.payment_attempt_id = allocations.payment_attempt_id;
ALTER TABLE commercial_payment_allocations ALTER COLUMN payment_id SET NOT NULL;
ALTER TABLE commercial_payment_allocations
    ADD CONSTRAINT commercial_allocation_payment_fk
        FOREIGN KEY (payment_id) REFERENCES commercial_payments(id) ON DELETE RESTRICT,
    DROP CONSTRAINT commercial_allocation_payment_invoice,
    ADD CONSTRAINT commercial_allocation_payment_invoice
        UNIQUE (payment_id, invoice_id);
CREATE FUNCTION cbms_commercial_allocation_payment_binding() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM commercial_payments
        WHERE id = NEW.payment_id AND payment_attempt_id = NEW.payment_attempt_id)
    THEN RAISE EXCEPTION 'Commercial allocation Payment binding is unavailable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_allocation_payment_binding
    BEFORE INSERT OR UPDATE ON commercial_payment_allocations
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_allocation_payment_binding();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_allocation_payment_binding ON commercial_payment_allocations;
DROP FUNCTION IF EXISTS cbms_commercial_allocation_payment_binding();
ALTER TABLE commercial_payment_allocations
    DROP CONSTRAINT IF EXISTS commercial_allocation_payment_invoice,
    DROP CONSTRAINT IF EXISTS commercial_allocation_payment_fk,
    DROP COLUMN IF EXISTS payment_id;
ALTER TABLE commercial_payment_allocations
    ADD CONSTRAINT commercial_allocation_payment_invoice UNIQUE (payment_attempt_id, invoice_id);
SQL);
    }
};
