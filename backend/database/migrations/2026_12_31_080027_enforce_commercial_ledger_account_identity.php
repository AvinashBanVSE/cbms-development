<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_commercial_ledger_account_identity_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE' THEN
        IF OLD.id = NEW.id
           AND OLD.context_reference = NEW.context_reference
           AND OLD.stable_reference = NEW.stable_reference
           AND OLD.created_at = NEW.created_at
           AND OLD.currency_code IS NULL
           AND NEW.currency_code = 'INR'
           AND NOT EXISTS (
               SELECT 1 FROM commercial_ledger_entries
                WHERE account_reference = OLD.stable_reference
           ) THEN
            RETURN NEW;
        END IF;
    END IF;

    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial ledger account identity is immutable';
END $$;

CREATE TRIGGER commercial_ledger_account_identity_immutable
    BEFORE UPDATE OR DELETE ON commercial_ledger_accounts
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_ledger_account_identity_guard();
CREATE TRIGGER commercial_ledger_account_identity_no_truncate
    BEFORE TRUNCATE ON commercial_ledger_accounts
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_ledger_account_identity_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_ledger_account_identity_no_truncate ON commercial_ledger_accounts;
DROP TRIGGER IF EXISTS commercial_ledger_account_identity_immutable ON commercial_ledger_accounts;
DROP FUNCTION IF EXISTS cbms_commercial_ledger_account_identity_guard();
SQL);
    }
};
