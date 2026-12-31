<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoices
    ADD CONSTRAINT commercial_invoice_snapshot_fields_binding CHECK (
        snapshot ? 'lines'
        AND snapshot ? 'due_at'
        AND jsonb_typeof(snapshot->'lines') = 'array'
        AND jsonb_typeof(snapshot->'due_at') = 'string'
        AND (snapshot->>'due_at')::timestamptz = due_at
        AND snapshot - 'lines' - 'due_at' = jsonb_build_object(
            'context_reference', context_reference,
            'commercial_account_reference', commercial_account_reference,
            'responsibility', jsonb_build_object(
                'seller_reference', seller_reference,
                'issuer_reference', issuer_reference,
                'billing_party_reference', billing_party_reference,
                'tax_context_reference', tax_context_reference
            ),
            'currency', currency,
            'total_minor', total_minor
        )
    );
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoices
    DROP CONSTRAINT IF EXISTS commercial_invoice_snapshot_fields_binding;
SQL);
    }
};
