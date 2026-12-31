<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_commercial_obligation_capacity_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    target_obligation_id uuid;
    target_payout_id uuid;
    obligation_limit bigint;
    active_allocation_total numeric;
BEGIN
    IF TG_TABLE_NAME = 'commercial_settlement_obligations' THEN
        target_obligation_id := NEW.id;
        PERFORM 1 FROM commercial_settlement_obligations WHERE id = target_obligation_id FOR UPDATE;
        SELECT amount_minor INTO obligation_limit FROM commercial_settlement_obligations WHERE id = target_obligation_id;
        IF EXISTS (
            SELECT 1
              FROM commercial_payout_allocations AS allocations
              JOIN commercial_payouts AS payouts ON payouts.id = allocations.payout_id
             WHERE allocations.obligation_id = target_obligation_id
               AND (allocations.currency <> (SELECT currency FROM commercial_settlement_obligations WHERE id = target_obligation_id)
                 OR payouts.currency <> (SELECT currency FROM commercial_settlement_obligations WHERE id = target_obligation_id)
                 OR payouts.context_reference <> (SELECT context_reference FROM commercial_settlement_obligations WHERE id = target_obligation_id)
                 OR payouts.beneficiary_reference <> (SELECT beneficiary_reference FROM commercial_settlement_obligations WHERE id = target_obligation_id))
        ) THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout allocation does not match its settlement obligation';
        END IF;
        SELECT COALESCE(sum(allocations.amount_minor), 0)
          INTO active_allocation_total
          FROM commercial_payout_allocations AS allocations
          JOIN commercial_payouts AS payouts ON payouts.id = allocations.payout_id
         WHERE allocations.obligation_id = target_obligation_id
           AND payouts.state IN ('pending', 'processing', 'successful');
        IF active_allocation_total > obligation_limit THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout allocations exceed settlement obligation capacity';
        END IF;
    ELSIF TG_TABLE_NAME = 'commercial_payout_allocations' THEN
        target_obligation_id := NEW.obligation_id;
        PERFORM 1 FROM commercial_settlement_obligations WHERE id = target_obligation_id FOR UPDATE;
        SELECT amount_minor INTO obligation_limit FROM commercial_settlement_obligations WHERE id = target_obligation_id;
        SELECT COALESCE(sum(allocations.amount_minor), 0)
          INTO active_allocation_total
          FROM commercial_payout_allocations AS allocations
          JOIN commercial_payouts AS payouts ON payouts.id = allocations.payout_id
         WHERE allocations.obligation_id = target_obligation_id
           AND payouts.state IN ('pending', 'processing', 'successful');
        IF active_allocation_total > obligation_limit THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout allocations exceed settlement obligation capacity';
        END IF;
    ELSE
        target_payout_id := NEW.id;
        FOR target_obligation_id IN
            SELECT DISTINCT obligation_id FROM commercial_payout_allocations
             WHERE payout_id = target_payout_id ORDER BY obligation_id
        LOOP
            PERFORM 1 FROM commercial_settlement_obligations WHERE id = target_obligation_id FOR UPDATE;
            SELECT amount_minor INTO obligation_limit FROM commercial_settlement_obligations WHERE id = target_obligation_id;
            SELECT COALESCE(sum(allocations.amount_minor), 0)
              INTO active_allocation_total
              FROM commercial_payout_allocations AS allocations
              JOIN commercial_payouts AS payouts ON payouts.id = allocations.payout_id
             WHERE allocations.obligation_id = target_obligation_id
               AND payouts.state IN ('pending', 'processing', 'successful');
            IF active_allocation_total > obligation_limit THEN
                RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout allocations exceed settlement obligation capacity';
            END IF;
        END LOOP;
    END IF;

    RETURN NULL;
END $$;

CREATE CONSTRAINT TRIGGER commercial_obligation_capacity_guard
    AFTER INSERT OR UPDATE ON commercial_settlement_obligations
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_obligation_capacity_guard();
CREATE CONSTRAINT TRIGGER commercial_allocation_obligation_capacity_guard
    AFTER INSERT ON commercial_payout_allocations
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_obligation_capacity_guard();
CREATE CONSTRAINT TRIGGER commercial_payout_obligation_capacity_guard
    AFTER INSERT OR UPDATE ON commercial_payouts
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_obligation_capacity_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_payout_obligation_capacity_guard ON commercial_payouts;
DROP TRIGGER IF EXISTS commercial_allocation_obligation_capacity_guard ON commercial_payout_allocations;
DROP TRIGGER IF EXISTS commercial_obligation_capacity_guard ON commercial_settlement_obligations;
DROP FUNCTION IF EXISTS cbms_commercial_obligation_capacity_guard();
SQL);
    }
};
