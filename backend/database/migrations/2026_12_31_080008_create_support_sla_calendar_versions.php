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
        Schema::create('support_sla_calendar_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('calendar_reference', 150);
            $table->string('calendar_version', 80);
            $table->string('timezone', 80);
            $table->jsonb('weekly_hours');
            $table->jsonb('holidays');
            $table->timestampTz('effective_from', 6);
            $table->timestampTz('effective_until', 6)->nullable();
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->unique(['calendar_reference', 'calendar_version'], 'support_sla_calendar_version_identity');
            $table->index(['calendar_reference', 'effective_from']);
        });

        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_support_sla_calendar_valid(weekly_hours jsonb, holidays jsonb)
RETURNS boolean LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE day_key text;
DECLARE windows jsonb;
DECLARE window_value jsonb;
DECLARE start_time text;
DECLARE end_time text;
DECLARE previous_end text;
BEGIN
    IF jsonb_typeof(weekly_hours) <> 'object' OR jsonb_typeof(holidays) <> 'array' THEN RETURN false; END IF;
    FOR day_key, windows IN SELECT key, value FROM jsonb_each(weekly_hours) LOOP
        IF day_key !~ '^[1-7]$' OR jsonb_typeof(windows) <> 'array' THEN RETURN false; END IF;
        previous_end := NULL;
        FOR window_value IN SELECT value FROM jsonb_array_elements(windows) LOOP
            IF jsonb_typeof(window_value) <> 'object'
                OR jsonb_object_length(window_value) <> 2
                OR NOT (window_value ? 'start') OR NOT (window_value ? 'end')
                OR jsonb_typeof(window_value->'start') <> 'string'
                OR jsonb_typeof(window_value->'end') <> 'string' THEN RETURN false; END IF;
            start_time := window_value->>'start';
            end_time := window_value->>'end';
            IF start_time !~ '^([01][0-9]|2[0-3]):[0-5][0-9]$'
                OR end_time !~ '^([01][0-9]|2[0-3]):[0-5][0-9]$'
                OR start_time >= end_time
                OR (previous_end IS NOT NULL AND start_time < previous_end) THEN RETURN false; END IF;
            previous_end := end_time;
        END LOOP;
    END LOOP;
    IF EXISTS (SELECT 1 FROM jsonb_array_elements(holidays) AS holiday(value)
        WHERE jsonb_typeof(value) <> 'string'
            OR value #>> '{}' !~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'
            OR to_char(to_date(value #>> '{}', 'YYYY-MM-DD'), 'YYYY-MM-DD') <> value #>> '{}') THEN
        RETURN false;
    END IF;
    IF (SELECT count(*) <> count(DISTINCT value #>> '{}') FROM jsonb_array_elements(holidays) AS holiday(value)) THEN
        RETURN false;
    END IF;
    RETURN true;
END $$;
ALTER TABLE support_sla_calendar_versions ADD CONSTRAINT support_sla_calendar_version_shape CHECK (
    length(btrim(calendar_reference)) > 0 AND length(btrim(calendar_version)) > 0 AND
    timezone = 'Asia/Kolkata' AND cbms_support_sla_calendar_valid(weekly_hours, holidays) AND
    length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0 AND
    (effective_until IS NULL OR effective_until > effective_from)
);
CREATE FUNCTION cbms_support_sla_calendar_version_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Support SLA calendar versions are immutable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER support_sla_calendar_version_immutable
    BEFORE UPDATE OR DELETE ON support_sla_calendar_versions
    FOR EACH ROW EXECUTE FUNCTION cbms_support_sla_calendar_version_guard();
CREATE TRIGGER support_sla_calendar_version_no_truncate
    BEFORE TRUNCATE ON support_sla_calendar_versions
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_support_sla_calendar_version_guard();
ALTER TABLE support_sla_calendar_versions ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS support_sla_calendar_version_immutable ON support_sla_calendar_versions;
DROP TRIGGER IF EXISTS support_sla_calendar_version_no_truncate ON support_sla_calendar_versions;
DROP FUNCTION IF EXISTS cbms_support_sla_calendar_version_guard();
DROP FUNCTION IF EXISTS cbms_support_sla_calendar_valid(jsonb, jsonb);
SQL);
        Schema::dropIfExists('support_sla_calendar_versions');
    }
};
