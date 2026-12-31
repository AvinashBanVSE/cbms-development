<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE UNIQUE INDEX commercial_one_reversal_per_journal
    ON commercial_ledger_journals (linked_journal_id) WHERE journal_kind = 'reversal';

CREATE FUNCTION cbms_validate_commercial_journal() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    journal commercial_ledger_journals%ROWTYPE;
    terms jsonb;
    balance numeric;
    lines jsonb;
BEGIN
    IF TG_TABLE_NAME = 'commercial_ledger_journals' THEN
        IF NOT EXISTS (SELECT 1 FROM commercial_ledger_history
            WHERE journal_id = NEW.id AND action = 'posted') THEN
            RAISE EXCEPTION 'Commercial journal lacks posting history';
        END IF;
        RETURN NEW;
    END IF;

    SELECT * INTO STRICT journal FROM commercial_ledger_journals WHERE id = NEW.journal_id FOR UPDATE;
    IF TG_TABLE_NAME = 'commercial_ledger_entries' THEN
        IF EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id)
            OR NOT EXISTS (SELECT 1 FROM commercial_ledger_accounts
                WHERE context_reference = journal.context_reference AND stable_reference = NEW.account_reference)
        THEN RAISE EXCEPTION 'Commercial ledger entry is unavailable'; END IF;
        RETURN NEW;
    END IF;

    -- The posting history seals the entries. Missing history aborts at commit.
    PERFORM 1 FROM commercial_ledger_periods WHERE context_reference = journal.context_reference
        AND stable_reference = journal.period_reference AND state = 'open' FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Commercial journal period is unavailable'; END IF;
    IF journal.journal_kind = 'original' THEN
        terms := journal.snapshot;
    ELSE
        terms := journal.snapshot->'posting';
        IF journal.linked_journal_id = journal.id OR NOT EXISTS (
            SELECT 1 FROM commercial_ledger_journals j JOIN commercial_ledger_history h ON h.journal_id = j.id
            WHERE j.id = journal.linked_journal_id AND j.context_reference = journal.context_reference
        ) OR journal.snapshot->>'linked_journal_id' IS DISTINCT FROM journal.linked_journal_id::text
          OR journal.snapshot->>'journal_kind' IS DISTINCT FROM journal.journal_kind
        THEN RAISE EXCEPTION 'Commercial correction link is unavailable'; END IF;
    END IF;

    SELECT sum(CASE side WHEN 'debit' THEN amount_minor ELSE -amount_minor END),
           jsonb_agg(jsonb_build_object('line_reference', line_reference,
                'account_reference', account_reference, 'side', side, 'amount_minor', amount_minor))
        INTO balance, lines FROM commercial_ledger_entries WHERE journal_id = journal.id;
    IF balance IS DISTINCT FROM 0 OR NEW.snapshot IS DISTINCT FROM journal.snapshot
        OR NEW.actor_reference <> journal.actor_reference OR NEW.reason <> journal.reason
        OR terms->>'context_reference' IS DISTINCT FROM journal.context_reference
        OR terms->>'period_reference' IS DISTINCT FROM journal.period_reference
        OR terms->>'source_event_reference' IS DISTINCT FROM journal.source_event_reference
        OR terms->>'idempotency_key' IS DISTINCT FROM journal.idempotency_key
        OR jsonb_typeof(terms->'entries') IS DISTINCT FROM 'array'
        OR jsonb_array_length(terms->'entries') IS DISTINCT FROM jsonb_array_length(lines)
        OR NOT (lines @> (terms->'entries') AND lines <@ (terms->'entries'))
    THEN RAISE EXCEPTION 'Commercial journal does not match balanced posting evidence'; END IF;

    IF journal.journal_kind = 'reversal' AND EXISTS (
        SELECT 1 FROM commercial_ledger_entries
        WHERE journal_id IN (journal.id, journal.linked_journal_id)
        GROUP BY account_reference, CASE WHEN journal_id = journal.id THEN side
            WHEN side = 'debit' THEN 'credit' ELSE 'debit' END
        HAVING sum(CASE WHEN journal_id = journal.id THEN amount_minor ELSE -amount_minor END) <> 0
    ) THEN RAISE EXCEPTION 'Commercial reversal is not an exact offset'; END IF;
    RETURN NEW;
END $$;
CREATE CONSTRAINT TRIGGER commercial_journal_requires_history AFTER INSERT ON commercial_ledger_journals
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION cbms_validate_commercial_journal();
CREATE TRIGGER commercial_entry_before_seal BEFORE INSERT ON commercial_ledger_entries
    FOR EACH ROW EXECUTE FUNCTION cbms_validate_commercial_journal();
CREATE TRIGGER commercial_posting_seal BEFORE INSERT ON commercial_ledger_history
    FOR EACH ROW EXECUTE FUNCTION cbms_validate_commercial_journal();
CREATE TRIGGER commercial_journals_no_truncate BEFORE TRUNCATE ON commercial_ledger_journals
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_ledger_immutable();
CREATE TRIGGER commercial_entries_no_truncate BEFORE TRUNCATE ON commercial_ledger_entries
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_ledger_immutable();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER commercial_entries_no_truncate ON commercial_ledger_entries;
DROP TRIGGER commercial_journals_no_truncate ON commercial_ledger_journals;
DROP TRIGGER commercial_posting_seal ON commercial_ledger_history;
DROP TRIGGER commercial_entry_before_seal ON commercial_ledger_entries;
DROP TRIGGER commercial_journal_requires_history ON commercial_ledger_journals;
DROP FUNCTION cbms_validate_commercial_journal();
DROP INDEX commercial_one_reversal_per_journal;
SQL);
    }
};
