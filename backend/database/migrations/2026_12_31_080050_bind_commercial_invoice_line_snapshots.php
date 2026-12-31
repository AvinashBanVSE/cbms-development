<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoice_lines
    ADD CONSTRAINT commercial_invoice_line_snapshot_binding CHECK (
        snapshot = jsonb_build_object(
            'line_reference', line_reference,
            'source_reference', source_reference,
            'product_reference', product_reference,
            'product_version', product_version,
            'price_reference', price_reference,
            'quantity', quantity,
            'amount_minor', amount_minor
        )
    );
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoice_lines
    DROP CONSTRAINT IF EXISTS commercial_invoice_line_snapshot_binding;
SQL);
    }
};
