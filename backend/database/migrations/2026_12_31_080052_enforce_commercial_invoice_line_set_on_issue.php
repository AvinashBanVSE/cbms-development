<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_commercial_invoice_lines_match_snapshot(target_invoice uuid, expected_lines jsonb)
RETURNS boolean LANGUAGE plpgsql STABLE AS $$
DECLARE
    expected jsonb;
    persisted jsonb;
BEGIN
    IF jsonb_typeof(expected_lines) IS DISTINCT FROM 'array' THEN
        RETURN false;
    END IF;
    SELECT COALESCE(jsonb_agg(line ORDER BY line->>'line_reference'), '[]'::jsonb)
      INTO expected
      FROM jsonb_array_elements(expected_lines) AS lines(line);
    SELECT COALESCE(jsonb_agg(snapshot ORDER BY line_reference), '[]'::jsonb)
      INTO persisted
      FROM commercial_invoice_lines
     WHERE invoice_id = target_invoice;
    RETURN expected = persisted;
END $$;

CREATE FUNCTION cbms_commercial_invoice_issue_lines_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.state = 'draft' AND NEW.state = 'open'
       AND NOT cbms_commercial_invoice_lines_match_snapshot(NEW.id, NEW.snapshot->'lines') THEN
        RAISE EXCEPTION 'Invoice lines do not match the accepted snapshot';
    END IF;
    RETURN NEW;
END $$;

CREATE TRIGGER commercial_invoice_snapshot_lines_guard
    BEFORE UPDATE ON commercial_invoices
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_invoice_issue_lines_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_invoice_snapshot_lines_guard ON commercial_invoices;
DROP FUNCTION IF EXISTS cbms_commercial_invoice_issue_lines_guard();
DROP FUNCTION IF EXISTS cbms_commercial_invoice_lines_match_snapshot(uuid, jsonb);
SQL);
    }
};
