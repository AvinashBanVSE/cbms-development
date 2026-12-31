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
        Schema::table('commercial_ledger_accounts', function (Blueprint $table): void {
            $table->char('currency_code', 3)->nullable();
        });
        Schema::table('commercial_ledger_journals', function (Blueprint $table): void {
            $table->char('currency_code', 3)->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_ledger_accounts ADD CONSTRAINT commercial_ledger_account_currency_shape
    CHECK (currency_code IS NULL OR currency_code ~ '^[A-Z]{3}$');
ALTER TABLE commercial_ledger_journals ADD CONSTRAINT commercial_ledger_journal_currency_shape
    CHECK (currency_code IS NULL OR currency_code ~ '^[A-Z]{3}$');

CREATE FUNCTION cbms_validate_commercial_ledger_currency() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    journal commercial_ledger_journals%ROWTYPE;
    account_currency char(3);
    terms jsonb;
BEGIN
    SELECT * INTO STRICT journal FROM commercial_ledger_journals WHERE id = NEW.journal_id FOR UPDATE;
    IF TG_TABLE_NAME = 'commercial_ledger_entries' THEN
        SELECT currency_code INTO account_currency FROM commercial_ledger_accounts
            WHERE context_reference = journal.context_reference AND stable_reference = NEW.account_reference;
        IF NOT FOUND OR journal.currency_code IS NULL OR account_currency IS NULL
            OR account_currency <> journal.currency_code THEN
            RAISE EXCEPTION 'Commercial ledger account currency does not match journal';
        END IF;
        RETURN NEW;
    END IF;

    terms := CASE WHEN journal.journal_kind = 'original'
        THEN journal.snapshot ELSE journal.snapshot->'posting' END;
    IF journal.currency_code IS NULL OR terms->>'currency_code' IS DISTINCT FROM journal.currency_code::text THEN
        RAISE EXCEPTION 'Commercial ledger journal currency does not match posting evidence';
    END IF;
    RETURN NEW;
END $$;

CREATE TRIGGER commercial_entry_currency_before_insert BEFORE INSERT ON commercial_ledger_entries
    FOR EACH ROW EXECUTE FUNCTION cbms_validate_commercial_ledger_currency();
CREATE TRIGGER commercial_history_currency_before_insert BEFORE INSERT ON commercial_ledger_history
    FOR EACH ROW EXECUTE FUNCTION cbms_validate_commercial_ledger_currency();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_history_currency_before_insert ON commercial_ledger_history;
DROP TRIGGER IF EXISTS commercial_entry_currency_before_insert ON commercial_ledger_entries;
DROP FUNCTION IF EXISTS cbms_validate_commercial_ledger_currency();
ALTER TABLE commercial_ledger_journals DROP CONSTRAINT IF EXISTS commercial_ledger_journal_currency_shape;
ALTER TABLE commercial_ledger_accounts DROP CONSTRAINT IF EXISTS commercial_ledger_account_currency_shape;
SQL);
        Schema::table('commercial_ledger_journals', function (Blueprint $table): void {
            $table->dropColumn('currency_code');
        });
        Schema::table('commercial_ledger_accounts', function (Blueprint $table): void {
            $table->dropColumn('currency_code');
        });
    }
};
