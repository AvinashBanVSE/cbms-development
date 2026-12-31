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
ALTER TABLE commercial_invoices ADD CONSTRAINT commercial_invoice_shape CHECK (
    currency = 'INR' AND total_minor >= 0 AND revision > 0 AND
    state IN ('draft','open','partially_paid','paid','past_due','void','uncollectible') AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(context_reference)) > 0 AND
    length(btrim(commercial_account_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND
    length(btrim(reason)) > 0
);
ALTER TABLE commercial_invoice_lines DROP CONSTRAINT commercial_invoice_line_shape;
ALTER TABLE commercial_invoice_lines ADD CONSTRAINT commercial_invoice_line_shape CHECK (
    product_version > 0 AND quantity > 0 AND amount_minor >= 0 AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(line_reference)) > 0 AND
    length(btrim(source_reference)) > 0 AND length(btrim(product_reference)) > 0 AND
    length(btrim(price_reference)) > 0
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoice_lines DROP CONSTRAINT commercial_invoice_line_shape;
ALTER TABLE commercial_invoice_lines ADD CONSTRAINT commercial_invoice_line_shape CHECK (
    product_version > 0 AND quantity > 0 AND amount_minor > 0 AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(line_reference)) > 0 AND
    length(btrim(source_reference)) > 0 AND length(btrim(product_reference)) > 0 AND
    length(btrim(price_reference)) > 0
);
ALTER TABLE commercial_invoices DROP CONSTRAINT commercial_invoice_shape;
ALTER TABLE commercial_invoices ADD CONSTRAINT commercial_invoice_shape CHECK (
    currency = 'INR' AND total_minor > 0 AND revision > 0 AND
    state IN ('draft','open','partially_paid','paid','past_due','void','uncollectible') AND
    jsonb_typeof(snapshot) = 'object' AND length(btrim(context_reference)) > 0 AND
    length(btrim(commercial_account_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND
    length(btrim(reason)) > 0
);
SQL);
    }
};
