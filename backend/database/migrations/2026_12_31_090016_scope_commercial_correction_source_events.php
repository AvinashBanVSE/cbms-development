<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_ledger_journals DROP CONSTRAINT commercial_ledger_source_event_identity;
CREATE UNIQUE INDEX commercial_ledger_original_source_event_identity
    ON commercial_ledger_journals (context_reference, source_event_reference)
    WHERE linked_journal_id IS NULL;
CREATE UNIQUE INDEX commercial_ledger_correction_source_event_identity
    ON commercial_ledger_journals (context_reference, source_event_reference, linked_journal_id)
    WHERE linked_journal_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Commercial correction source-event identity cannot be downgraded without losing linked financial evidence.',
        );
    }
};
