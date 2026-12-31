<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_reference_data_activations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('dataset', 100);
            $table->unsignedBigInteger('version');
            $table->uuid('batch_reference');
            $table->unsignedBigInteger('previous_version')->nullable();
            $table->uuid('request_key')->unique('platform_reference_activation_request_uq');
            $table->char('request_fingerprint', 64);
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('activated_at', 6);
            $table->unique(['dataset', 'version'], 'platform_reference_activation_version_uq');
            $table->unique(['dataset', 'version', 'id'], 'platform_reference_activation_binding_uq');
            $table->foreign('batch_reference', 'platform_reference_activation_batch_fk')
                ->references('id')->on('platform_reference_data_import_batches')->restrictOnDelete();
            $table->foreign(['dataset', 'previous_version'], 'platform_reference_activation_previous_fk')
                ->references(['dataset', 'version'])->on('platform_reference_data_activations')->restrictOnDelete();
        });

        Schema::create('platform_reference_data_active_versions', function (Blueprint $table): void {
            $table->string('dataset', 100)->primary();
            $table->unsignedBigInteger('version');
            $table->uuid('activation_reference')->unique('platform_reference_active_activation_uq');
            $table->timestampTz('activated_at', 6);
            $table->foreign(['dataset', 'version', 'activation_reference'], 'platform_reference_active_version_fk')
                ->references(['dataset', 'version', 'id'])->on('platform_reference_data_activations')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE platform_reference_data_activations ADD CONSTRAINT platform_reference_activation_shape CHECK (
    dataset ~ '^[a-z][a-z0-9_.-]{0,99}$' AND version > 0 AND
    (previous_version IS NULL OR (previous_version > 0 AND previous_version < version)) AND
    request_fingerprint ~ '^[a-f0-9]{64}$' AND
    length(btrim(actor_reference)) BETWEEN 1 AND 150 AND actor_reference !~ '[[:cntrl:]]' AND
    length(btrim(reason)) BETWEEN 1 AND 500 AND reason !~ '[[:cntrl:]]'
);
ALTER TABLE platform_reference_data_active_versions ADD CONSTRAINT platform_reference_active_version_shape CHECK (
    dataset ~ '^[a-z][a-z0-9_.-]{0,99}$' AND version > 0
);
CREATE FUNCTION cbms_reference_data_activation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Reference-data activation history is append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER platform_reference_data_activations_immutable BEFORE UPDATE OR DELETE
    ON platform_reference_data_activations FOR EACH ROW EXECUTE FUNCTION cbms_reference_data_activation_guard();
CREATE TRIGGER platform_reference_data_activations_no_truncate BEFORE TRUNCATE
    ON platform_reference_data_activations FOR EACH STATEMENT EXECUTE FUNCTION cbms_reference_data_activation_guard();
ALTER TABLE platform_reference_data_activations ENABLE ROW LEVEL SECURITY;
ALTER TABLE platform_reference_data_active_versions ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        if (DB::table('platform_reference_data_activations')->exists()
            || DB::table('platform_reference_data_active_versions')->exists()) {
            throw new LogicException('Populated reference-data activation history cannot be rolled back destructively.');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS platform_reference_data_activations_no_truncate ON platform_reference_data_activations;
DROP TRIGGER IF EXISTS platform_reference_data_activations_immutable ON platform_reference_data_activations;
DROP FUNCTION IF EXISTS cbms_reference_data_activation_guard();
SQL);
        Schema::dropIfExists('platform_reference_data_active_versions');
        Schema::dropIfExists('platform_reference_data_activations');
    }
};
