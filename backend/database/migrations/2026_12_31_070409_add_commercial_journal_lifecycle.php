<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_ledger_journals DROP CONSTRAINT commercial_ledger_journal_shape;
ALTER TABLE commercial_ledger_history DROP CONSTRAINT commercial_ledger_history_shape;
ALTER TABLE commercial_ledger_journals ALTER COLUMN state SET DEFAULT 'draft';
ALTER TABLE commercial_ledger_journals ADD CONSTRAINT commercial_ledger_journal_shape CHECK (
    state IN ('draft','posted','discarded') AND jsonb_typeof(snapshot) = 'object' AND
    length(btrim(context_reference)) > 0 AND length(btrim(period_reference)) > 0 AND
    length(btrim(source_event_reference)) > 0 AND length(btrim(idempotency_key)) > 0 AND
    length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
);
ALTER TABLE commercial_ledger_history ADD CONSTRAINT commercial_ledger_history_shape CHECK (
    action IN ('drafted','posted','discarded') AND jsonb_typeof(snapshot) = 'object' AND
    length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
);

DROP INDEX commercial_one_reversal_per_journal;
CREATE UNIQUE INDEX commercial_one_reversal_per_journal
    ON commercial_ledger_journals (linked_journal_id)
    WHERE journal_kind = 'reversal' AND state = 'posted';

CREATE OR REPLACE FUNCTION cbms_commercial_ledger_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_TABLE_NAME = 'commercial_ledger_journals' AND TG_OP = 'UPDATE' THEN
        IF OLD.state <> 'draft' OR NEW.state NOT IN ('posted','discarded') OR
           (to_jsonb(NEW) - 'state' - 'updated_at') IS DISTINCT FROM
           (to_jsonb(OLD) - 'state' - 'updated_at') OR NOT EXISTS (
               SELECT 1 FROM commercial_ledger_history
               WHERE journal_id = NEW.id AND action = NEW.state AND snapshot = NEW.snapshot
           ) THEN
            RAISE EXCEPTION 'Commercial journal permits only a history-backed Draft terminal transition';
        END IF;
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Posted commercial ledger records are immutable';
END $$;

CREATE OR REPLACE FUNCTION cbms_validate_commercial_journal() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    journal commercial_ledger_journals%ROWTYPE;
    terms jsonb;
    balance numeric;
    lines jsonb;
BEGIN
    IF TG_TABLE_NAME = 'commercial_ledger_journals' THEN
        SELECT * INTO STRICT journal FROM commercial_ledger_journals WHERE id = NEW.id;
        IF journal.state = 'draft' AND (
               NOT EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'drafted') OR
               EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action IN ('posted','discarded'))
           ) OR journal.state = 'posted' AND (
               NOT EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'drafted') OR
               NOT EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'posted') OR
               EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'discarded')
           ) OR journal.state = 'discarded' AND (
               NOT EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'drafted') OR
               NOT EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'discarded') OR
               EXISTS (SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'posted')
           ) THEN
            RAISE EXCEPTION 'Commercial journal lifecycle history does not match its final state';
        END IF;
        RETURN NEW;
    END IF;

    SELECT * INTO STRICT journal FROM commercial_ledger_journals WHERE id = NEW.journal_id FOR UPDATE;
    IF TG_TABLE_NAME = 'commercial_ledger_entries' THEN
        IF journal.state <> 'draft' OR EXISTS (
               SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id
           ) OR NOT EXISTS (
               SELECT 1 FROM commercial_ledger_accounts
               WHERE context_reference = journal.context_reference AND stable_reference = NEW.account_reference
           ) THEN
            RAISE EXCEPTION 'Commercial ledger entry is unavailable';
        END IF;
        RETURN NEW;
    END IF;

    IF TG_TABLE_NAME <> 'commercial_ledger_history' OR NEW.snapshot IS DISTINCT FROM journal.snapshot THEN
        RAISE EXCEPTION 'Commercial journal history does not match its immutable snapshot';
    END IF;
    IF NEW.action = 'drafted' THEN
        IF journal.state <> 'draft' OR EXISTS (
               SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id
           ) OR NEW.actor_reference <> journal.actor_reference OR NEW.reason <> journal.reason THEN
            RAISE EXCEPTION 'Commercial journal draft history is unavailable';
        END IF;
    ELSIF NEW.action = 'posted' THEN
        IF journal.state <> 'draft' OR NOT EXISTS (
               SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'drafted'
           ) THEN
            RAISE EXCEPTION 'Commercial journal posting transition is unavailable';
        END IF;
    ELSIF NEW.action = 'discarded' THEN
        IF journal.state <> 'draft' OR NOT EXISTS (
               SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'drafted'
           ) OR EXISTS (
               SELECT 1 FROM commercial_ledger_history WHERE journal_id = journal.id AND action = 'posted'
           ) THEN
            RAISE EXCEPTION 'Commercial journal discard transition is unavailable';
        END IF;
    ELSE
        RAISE EXCEPTION 'Commercial journal history action is unavailable';
    END IF;

    IF NEW.action = 'posted' THEN
        PERFORM 1 FROM commercial_ledger_periods WHERE context_reference = journal.context_reference
            AND stable_reference = journal.period_reference AND state = 'open' FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Commercial journal period is unavailable'; END IF;
    END IF;
    IF journal.journal_kind = 'original' THEN
        terms := journal.snapshot;
    ELSE
        terms := journal.snapshot->'posting';
        IF journal.linked_journal_id = journal.id OR NOT EXISTS (
            SELECT 1 FROM commercial_ledger_journals j JOIN commercial_ledger_history h ON h.journal_id = j.id
            WHERE j.id = journal.linked_journal_id AND j.context_reference = journal.context_reference
                AND j.state = 'posted' AND h.action = 'posted'
        ) OR journal.snapshot->>'linked_journal_id' IS DISTINCT FROM journal.linked_journal_id::text
          OR journal.snapshot->>'journal_kind' IS DISTINCT FROM journal.journal_kind
        THEN RAISE EXCEPTION 'Commercial correction link is unavailable'; END IF;
    END IF;

    SELECT sum(CASE side WHEN 'debit' THEN amount_minor ELSE -amount_minor END),
           jsonb_agg(jsonb_build_object('line_reference', line_reference,
                'account_reference', account_reference, 'side', side, 'amount_minor', amount_minor))
        INTO balance, lines FROM commercial_ledger_entries WHERE journal_id = journal.id;
    IF balance IS DISTINCT FROM 0 OR
        terms->>'context_reference' IS DISTINCT FROM journal.context_reference OR
        terms->>'period_reference' IS DISTINCT FROM journal.period_reference OR
        terms->>'source_event_reference' IS DISTINCT FROM journal.source_event_reference OR
        terms->>'idempotency_key' IS DISTINCT FROM journal.idempotency_key OR
        jsonb_typeof(terms->'entries') IS DISTINCT FROM 'array' OR
        jsonb_array_length(terms->'entries') IS DISTINCT FROM jsonb_array_length(lines) OR
        NOT (lines @> (terms->'entries') AND lines <@ (terms->'entries')) THEN
        RAISE EXCEPTION 'Commercial journal does not match balanced posting evidence';
    END IF;

    IF journal.journal_kind = 'reversal' AND EXISTS (
        SELECT 1 FROM commercial_ledger_entries
        WHERE journal_id IN (journal.id, journal.linked_journal_id)
        GROUP BY account_reference, CASE WHEN journal_id = journal.id THEN side
            WHEN side = 'debit' THEN 'credit' ELSE 'debit' END
        HAVING sum(CASE WHEN journal_id = journal.id THEN amount_minor ELSE -amount_minor END) <> 0
    ) THEN RAISE EXCEPTION 'Commercial reversal is not an exact offset'; END IF;
    RETURN NEW;
END $$;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Commercial journal lifecycle history cannot be downgraded without discarding immutable evidence.');
    }
};
