<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_commercial_payout_allocation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Commercial payout allocations are immutable';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_payout_allocation_immutable
    BEFORE UPDATE OR DELETE ON commercial_payout_allocations
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_payout_allocation_guard();
CREATE TRIGGER commercial_payout_allocation_no_truncate
    BEFORE TRUNCATE ON commercial_payout_allocations
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_payout_allocation_guard();

CREATE FUNCTION cbms_commercial_payout_allocation_alignment_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    target_payout_id uuid;
    payout_row commercial_payouts%ROWTYPE;
    allocation_count bigint;
    allocation_total numeric;
BEGIN
    IF TG_TABLE_NAME = 'commercial_payouts' THEN
        target_payout_id := NEW.id;
    ELSE
        target_payout_id := NEW.payout_id;
    END IF;

    SELECT * INTO payout_row FROM commercial_payouts WHERE id = target_payout_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout allocation has no payout';
    END IF;

    SELECT count(*), COALESCE(sum(amount_minor), 0)
      INTO allocation_count, allocation_total
      FROM commercial_payout_allocations WHERE payout_id = target_payout_id;
    IF allocation_count = 0 OR allocation_total <> payout_row.amount_minor THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout amount must equal its immutable allocations';
    END IF;

    IF EXISTS (
        SELECT 1
          FROM commercial_payout_allocations AS allocations
          JOIN commercial_settlement_obligations AS obligations ON obligations.id = allocations.obligation_id
         WHERE allocations.payout_id = target_payout_id
           AND (allocations.currency <> payout_row.currency
             OR obligations.currency <> payout_row.currency
             OR obligations.context_reference <> payout_row.context_reference
             OR obligations.beneficiary_reference <> payout_row.beneficiary_reference
             OR allocations.amount_minor > obligations.amount_minor)
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout allocation does not match its eligible obligation';
    END IF;

    RETURN NULL;
END $$;

CREATE CONSTRAINT TRIGGER commercial_payout_parent_allocation_alignment
    AFTER INSERT OR UPDATE ON commercial_payouts
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_payout_allocation_alignment_guard();
CREATE CONSTRAINT TRIGGER commercial_payout_allocation_parent_alignment
    AFTER INSERT ON commercial_payout_allocations
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_payout_allocation_alignment_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_payout_allocation_parent_alignment ON commercial_payout_allocations;
DROP TRIGGER IF EXISTS commercial_payout_parent_allocation_alignment ON commercial_payouts;
DROP FUNCTION IF EXISTS cbms_commercial_payout_allocation_alignment_guard();
DROP TRIGGER IF EXISTS commercial_payout_allocation_no_truncate ON commercial_payout_allocations;
DROP TRIGGER IF EXISTS commercial_payout_allocation_immutable ON commercial_payout_allocations;
DROP FUNCTION IF EXISTS cbms_commercial_payout_allocation_guard();
SQL);
    }
};
