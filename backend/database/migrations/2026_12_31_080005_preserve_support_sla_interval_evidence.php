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
        Schema::create('support_ticket_sla_measurement_interval_evidence', function (Blueprint $table): void {
            $table->uuid('measurement_id')->primary();
            $table->jsonb('interval_snapshot');
            $table->char('interval_digest', 64);
            $table->timestampTz('recorded_at', 6);
            $table->foreign('measurement_id')->references('id')->on('support_ticket_sla_measurements')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE support_ticket_sla_measurement_interval_evidence ADD CONSTRAINT support_ticket_sla_interval_evidence_shape CHECK (
    jsonb_typeof(interval_snapshot) = 'object' AND
    jsonb_typeof(interval_snapshot->'countable') = 'array' AND
    jsonb_typeof(interval_snapshot->'customer_wait') = 'array' AND
    interval_digest ~ '^[a-f0-9]{64}$'
);
CREATE FUNCTION cbms_support_ticket_sla_interval_evidence_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Support SLA interval evidence is append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER support_ticket_sla_interval_evidence_immutable BEFORE UPDATE OR DELETE
    ON support_ticket_sla_measurement_interval_evidence FOR EACH ROW EXECUTE FUNCTION cbms_support_ticket_sla_interval_evidence_guard();
CREATE TRIGGER support_ticket_sla_interval_evidence_no_truncate BEFORE TRUNCATE
    ON support_ticket_sla_measurement_interval_evidence FOR EACH STATEMENT EXECUTE FUNCTION cbms_support_ticket_sla_interval_evidence_guard();
ALTER TABLE support_ticket_sla_measurement_interval_evidence ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS support_ticket_sla_interval_evidence_no_truncate ON support_ticket_sla_measurement_interval_evidence;
DROP TRIGGER IF EXISTS support_ticket_sla_interval_evidence_immutable ON support_ticket_sla_measurement_interval_evidence;
DROP FUNCTION IF EXISTS cbms_support_ticket_sla_interval_evidence_guard();
SQL);
        Schema::dropIfExists('support_ticket_sla_measurement_interval_evidence');
    }
};
