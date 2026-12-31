<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE platform_reference_data_import_batches ADD CONSTRAINT platform_reference_data_batch_snapshot_provenance CHECK (
    jsonb_typeof(batch_snapshot) = 'object' AND
    batch_snapshot->>'dataset' = dataset AND
    batch_snapshot->>'version' = version::text AND
    batch_snapshot->>'source_reference' = source_reference AND
    batch_snapshot->>'source_digest' = source_digest AND
    COALESCE(jsonb_typeof(batch_snapshot->'records') = 'array', false) AND
    COALESCE(jsonb_array_length(batch_snapshot->'records') > 0, false)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE platform_reference_data_import_batches DROP CONSTRAINT IF EXISTS platform_reference_data_batch_snapshot_provenance');
    }
};
