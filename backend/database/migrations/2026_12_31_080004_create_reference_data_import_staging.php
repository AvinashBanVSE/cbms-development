<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_reference_data_import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('dataset', 100);
            $table->unsignedBigInteger('version');
            $table->string('source_reference', 250);
            $table->char('source_digest', 64);
            $table->char('batch_digest', 64);
            $table->jsonb('batch_snapshot');
            $table->string('state', 12)->default('staged');
            $table->timestampTz('staged_at', 6);
            $table->unique(['dataset', 'version'], 'platform_reference_data_batch_version_uq');
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE platform_reference_data_import_batches ADD CONSTRAINT platform_reference_data_batch_shape CHECK (
    dataset ~ '^[a-z][a-z0-9_.-]{0,99}$' AND version > 0 AND
    length(btrim(source_reference)) BETWEEN 1 AND 250 AND source_digest ~ '^[a-f0-9]{64}$' AND
    batch_digest ~ '^[a-f0-9]{64}$' AND jsonb_typeof(batch_snapshot) = 'object' AND
    batch_snapshot->>'dataset' = dataset AND batch_snapshot->>'version' = version::text AND
    state = 'staged'
);
CREATE FUNCTION cbms_reference_data_import_stage_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Reference-data import batches are append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER platform_reference_data_import_batches_immutable BEFORE UPDATE OR DELETE
    ON platform_reference_data_import_batches FOR EACH ROW EXECUTE FUNCTION cbms_reference_data_import_stage_guard();
CREATE TRIGGER platform_reference_data_import_batches_no_truncate BEFORE TRUNCATE
    ON platform_reference_data_import_batches FOR EACH STATEMENT EXECUTE FUNCTION cbms_reference_data_import_stage_guard();
ALTER TABLE platform_reference_data_import_batches ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS platform_reference_data_import_batches_no_truncate ON platform_reference_data_import_batches;
DROP TRIGGER IF EXISTS platform_reference_data_import_batches_immutable ON platform_reference_data_import_batches;
DROP FUNCTION IF EXISTS cbms_reference_data_import_stage_guard();
SQL);
        Schema::dropIfExists('platform_reference_data_import_batches');
    }
};
