<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_guard_commercial_invoice_transition() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.state IS DISTINCT FROM OLD.state THEN
        IF NEW.revision <> OLD.revision + 1 OR NOT (
            (OLD.state = 'draft' AND NEW.state IN ('open', 'void')) OR
            (OLD.state = 'open' AND NEW.state IN ('partially_paid', 'paid', 'past_due', 'void', 'uncollectible')) OR
            (OLD.state = 'partially_paid' AND NEW.state IN ('paid', 'past_due', 'uncollectible')) OR
            (OLD.state = 'past_due' AND NEW.state IN ('partially_paid', 'paid', 'void', 'uncollectible')) OR
            (OLD.state = 'uncollectible' AND NEW.state IN ('open', 'partially_paid', 'past_due'))
        ) THEN
            RAISE EXCEPTION 'Commercial invoice transition is unavailable';
        END IF;
    ELSIF NEW.revision IS DISTINCT FROM OLD.revision THEN
        RAISE EXCEPTION 'Commercial invoice revision requires a state transition';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_invoice_transition_guard
    BEFORE UPDATE ON commercial_invoices
    FOR EACH ROW EXECUTE FUNCTION cbms_guard_commercial_invoice_transition();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_invoice_transition_guard ON commercial_invoices;
DROP FUNCTION IF EXISTS cbms_guard_commercial_invoice_transition();
SQL);
    }
};
