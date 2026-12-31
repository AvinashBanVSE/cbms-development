<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoices DROP CONSTRAINT commercial_invoice_shape;
ALTER TABLE commercial_invoice_lines DROP CONSTRAINT commercial_invoice_line_shape;
ALTER TABLE commercial_invoices ADD CONSTRAINT commercial_invoice_shape CHECK (
    currency = 'INR' AND total_minor >= 0 AND revision > 0 AND
    state IN ('draft','open','partially_paid','paid','past_due','void','uncollectible') AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(context_reference)) > 0 AND
    length(btrim(commercial_account_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND
    length(btrim(reason)) > 0
);
ALTER TABLE commercial_invoice_lines ADD CONSTRAINT commercial_invoice_line_shape CHECK (
    product_version > 0 AND quantity > 0 AND amount_minor >= 0 AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(line_reference)) > 0 AND
    length(btrim(source_reference)) > 0 AND length(btrim(product_reference)) > 0 AND
    length(btrim(price_reference)) > 0
);
CREATE FUNCTION cbms_preserve_invoice_terms() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_TABLE_NAME = 'commercial_invoice_lines' THEN
        PERFORM 1 FROM commercial_invoices WHERE id = NEW.invoice_id AND state = 'draft' FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Invoice is not a draft'; END IF;
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Invoice history must be preserved'; END IF;
    IF ROW(OLD.id, OLD.context_reference, OLD.commercial_account_reference, OLD.currency,
           OLD.total_minor, OLD.due_at, OLD.snapshot, OLD.created_at)
       IS DISTINCT FROM ROW(NEW.id, NEW.context_reference, NEW.commercial_account_reference,
           NEW.currency, NEW.total_minor, NEW.due_at, NEW.snapshot, NEW.created_at)
       OR (OLD.state <> 'draft' AND NEW.state = 'draft') THEN
        RAISE EXCEPTION 'Invoice terms are immutable';
    END IF;
    IF OLD.state = 'draft' AND NEW.state = 'open' AND NEW.total_minor IS DISTINCT FROM
        (SELECT sum(amount_minor) FROM commercial_invoice_lines WHERE invoice_id = OLD.id)
    THEN RAISE EXCEPTION 'Invoice line total is unavailable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_invoice_terms_guard BEFORE UPDATE OR DELETE ON commercial_invoices
    FOR EACH ROW EXECUTE FUNCTION cbms_preserve_invoice_terms();
CREATE TRIGGER commercial_invoice_line_insert_guard BEFORE INSERT ON commercial_invoice_lines
    FOR EACH ROW EXECUTE FUNCTION cbms_preserve_invoice_terms();
SQL);
    }

    public function down(): void
    {
        // Existing zero-payable records must prevent an incompatible downgrade.
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoices DROP CONSTRAINT commercial_invoice_shape;
ALTER TABLE commercial_invoice_lines DROP CONSTRAINT commercial_invoice_line_shape;
ALTER TABLE commercial_invoices ADD CONSTRAINT commercial_invoice_shape CHECK (
    currency = 'INR' AND total_minor > 0 AND revision > 0 AND
    state IN ('draft','open','partially_paid','paid','past_due','void','uncollectible') AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(context_reference)) > 0 AND
    length(btrim(commercial_account_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND
    length(btrim(reason)) > 0
);
ALTER TABLE commercial_invoice_lines ADD CONSTRAINT commercial_invoice_line_shape CHECK (
    product_version > 0 AND quantity > 0 AND amount_minor > 0 AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(line_reference)) > 0 AND
    length(btrim(source_reference)) > 0 AND length(btrim(product_reference)) > 0 AND
    length(btrim(price_reference)) > 0
);
DROP TRIGGER commercial_invoice_line_insert_guard ON commercial_invoice_lines;
DROP TRIGGER commercial_invoice_terms_guard ON commercial_invoices;
DROP FUNCTION cbms_preserve_invoice_terms();
SQL);
    }
};
