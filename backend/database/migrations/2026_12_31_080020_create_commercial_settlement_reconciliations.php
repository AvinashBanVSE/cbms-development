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
        Schema::create('commercial_settlement_reconciliations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('context_reference', 150);
            $table->uuid('obligation_id');
            $table->string('reconciliation_reference', 150);
            $table->string('outcome', 30);
            $table->char('source_fingerprint', 64);
            $table->jsonb('report');
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->foreign('obligation_id')->references('id')->on('commercial_settlement_obligations')
                ->restrictOnDelete();
            $table->unique(['context_reference', 'reconciliation_reference'],
                'commercial_settlement_reconciliation_reference_identity');
        });
        Schema::create('commercial_settlement_reconciliation_history', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('reconciliation_id');
            $table->string('outcome', 30);
            $table->char('source_fingerprint', 64);
            $table->jsonb('report');
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('recorded_at', 6);
            $table->foreign('reconciliation_id')->references('id')->on('commercial_settlement_reconciliations')
                ->restrictOnDelete();
            $table->unique(['reconciliation_id', 'source_fingerprint'],
                'commercial_settlement_reconciliation_history_identity');
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_settlement_reconciliations ADD CONSTRAINT commercial_settlement_reconciliation_shape CHECK (
    outcome IN ('matched','exception','uncertain') AND source_fingerprint ~ '^[a-f0-9]{64}$' AND
    jsonb_typeof(report) = 'object' AND length(btrim(context_reference)) > 0 AND
    length(btrim(reconciliation_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND
    length(btrim(reason)) > 0
);
ALTER TABLE commercial_settlement_reconciliation_history ADD CONSTRAINT commercial_settlement_reconciliation_history_shape CHECK (
    outcome IN ('matched','exception','uncertain') AND source_fingerprint ~ '^[a-f0-9]{64}$' AND
    jsonb_typeof(report) = 'object' AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
);
CREATE FUNCTION cbms_commercial_settlement_reconciliation_history_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Commercial settlement reconciliation history is append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_settlement_reconciliation_history_immutable
    BEFORE UPDATE OR DELETE ON commercial_settlement_reconciliation_history
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_settlement_reconciliation_history_guard();
CREATE TRIGGER commercial_settlement_reconciliation_history_no_truncate
    BEFORE TRUNCATE ON commercial_settlement_reconciliation_history
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_settlement_reconciliation_history_guard();
ALTER TABLE commercial_settlement_reconciliations ENABLE ROW LEVEL SECURITY;
ALTER TABLE commercial_settlement_reconciliation_history ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_settlement_reconciliation_history_no_truncate ON commercial_settlement_reconciliation_history;
DROP TRIGGER IF EXISTS commercial_settlement_reconciliation_history_immutable ON commercial_settlement_reconciliation_history;
DROP FUNCTION IF EXISTS cbms_commercial_settlement_reconciliation_history_guard();
SQL);
        Schema::dropIfExists('commercial_settlement_reconciliation_history');
        Schema::dropIfExists('commercial_settlement_reconciliations');
    }
};
