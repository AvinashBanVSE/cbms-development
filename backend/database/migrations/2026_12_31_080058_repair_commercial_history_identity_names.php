<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
LOCK TABLE commercial_payment_attempt_history, commercial_payment_history IN SHARE ROW EXCLUSIVE MODE;
DO $$
DECLARE
    history_table oid := to_regclass('commercial_payment_history');
    history_schema name;
    prior_constraint boolean;
    corrected_constraint boolean;
    corrected_relation boolean;
    target record;
BEGIN
    IF history_table IS NULL THEN
        RAISE EXCEPTION 'Commercial payment history table is unavailable for identity repair';
    END IF;

    -- Names alone cannot attest a historical key. Check both ordered, non-null
    -- columns and the live unique index before changing any catalog object.
    FOR target IN
        SELECT * FROM (VALUES
            ('commercial_payment_attempt_history'::regclass, 'attempt_id'),
            (history_table::regclass, 'payment_id')
        ) AS required_keys(table_id, identity_column)
    LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_constraint c
            JOIN pg_index i ON i.indexrelid = c.conindid AND i.indrelid = c.conrelid
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attname = target.identity_column
            JOIN pg_attribute r ON r.attrelid = c.conrelid AND r.attname = 'revision'
            WHERE c.conrelid = target.table_id AND c.contype = 'u'
              AND c.conkey = ARRAY[a.attnum, r.attnum] AND a.attnotnull AND r.attnotnull
              AND c.convalidated AND NOT c.condeferrable
              AND i.indisunique AND i.indisvalid AND i.indisready AND i.indislive
              AND i.indpred IS NULL AND i.indexprs IS NULL
              AND (c.conrelid <> history_table OR c.conname IN
                   ('commercial_payment_history_identity','commercial_payment_lifecycle_history_identity'))
        ) THEN
            RAISE EXCEPTION 'Invalid commercial history key on %', target.table_id;
        END IF;
    END LOOP;

    SELECT namespace.nspname
      INTO history_schema
      FROM pg_class AS relation
      JOIN pg_namespace AS namespace ON namespace.oid = relation.relnamespace
     WHERE relation.oid = history_table;

    SELECT EXISTS (
        SELECT 1 FROM pg_constraint
         WHERE conrelid = history_table
           AND conname = 'commercial_payment_history_identity'
           AND contype = 'u'
    ) INTO prior_constraint;

    SELECT EXISTS (
        SELECT 1 FROM pg_constraint
         WHERE conrelid = history_table
           AND conname = 'commercial_payment_lifecycle_history_identity'
           AND contype = 'u'
    ) INTO corrected_constraint;

    IF prior_constraint AND corrected_constraint THEN
        RAISE EXCEPTION 'Both prior and corrected Commercial payment history identities exist';
    ELSIF prior_constraint THEN
        SELECT EXISTS (
            SELECT 1 FROM pg_class AS relation
             WHERE relation.relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = history_schema)
               AND relation.relname = 'commercial_payment_lifecycle_history_identity'
        ) INTO corrected_relation;

        IF corrected_relation THEN
            RAISE EXCEPTION 'Corrected Commercial payment history index name is already occupied';
        END IF;

        ALTER TABLE commercial_payment_history
            RENAME CONSTRAINT commercial_payment_history_identity
            TO commercial_payment_lifecycle_history_identity;
    ELSIF NOT corrected_constraint THEN
        RAISE EXCEPTION 'Neither prior nor corrected Commercial payment history identity exists';
    END IF;
END $$;

CREATE OR REPLACE FUNCTION cbms_commercial_payment_lifecycle_history_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Commercial payment history is append only'; END IF;
    RETURN NEW;
END $$;

CREATE OR REPLACE TRIGGER commercial_payment_history_immutable
    BEFORE UPDATE OR DELETE ON commercial_payment_history
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_payment_lifecycle_history_guard();
CREATE OR REPLACE TRIGGER commercial_payment_history_no_truncate
    BEFORE TRUNCATE ON commercial_payment_history
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_payment_lifecycle_history_guard();
SQL);
    }

    public function down(): void
    {
        // Keep the forward-compatible names and protections. Reinstating the old
        // function or relation name can collide with commercial_payment_attempt_history.
    }
};
