<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_commercial_payout_history_alignment_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    target_payout_id uuid;
    payout_row commercial_payouts%ROWTYPE;
    history_count bigint;
    first_revision bigint;
    last_revision bigint;
    latest_state text;
    latest_actor text;
    latest_reason text;
    latest_snapshot jsonb;
BEGIN
    IF TG_TABLE_NAME = 'commercial_payouts' THEN
        target_payout_id := NEW.id;
    ELSE
        target_payout_id := NEW.payout_id;
    END IF;

    SELECT * INTO payout_row FROM commercial_payouts WHERE id = target_payout_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout history has no current payout';
    END IF;

    SELECT count(*), min(revision), max(revision)
      INTO history_count, first_revision, last_revision
      FROM commercial_payout_history WHERE payout_id = target_payout_id;
    IF history_count <> payout_row.revision OR first_revision IS DISTINCT FROM 1
        OR last_revision IS DISTINCT FROM payout_row.revision THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout state must match complete immutable history';
    END IF;

    IF EXISTS (
        SELECT 1
          FROM (
              SELECT revision, state, snapshot,
                     lag(state) OVER (ORDER BY revision) AS previous_state
                FROM commercial_payout_history
               WHERE payout_id = target_payout_id
          ) AS entries
         WHERE snapshot->>'payout_id' IS DISTINCT FROM target_payout_id::text
            OR (revision = 1 AND (state <> 'pending' OR snapshot->>'state' <> 'pending'))
            OR (revision > 1 AND NOT (
                (previous_state = 'pending' AND state IN ('processing', 'successful', 'failed', 'cancelled'))
                OR (previous_state = 'processing' AND state IN ('successful', 'failed'))
            ))
            OR (state IN ('processing', 'cancelled') AND (
                snapshot->>'from_state' IS DISTINCT FROM previous_state
                OR snapshot->>'to_state' IS DISTINCT FROM state
                OR snapshot->>'revision' IS DISTINCT FROM revision::text
            ))
            OR (state IN ('successful', 'failed') AND (
                snapshot->>'outcome' IS DISTINCT FROM state
                OR NULLIF(btrim(snapshot->>'provider_reference'), '') IS NULL
                OR NULLIF(btrim(snapshot->>'evidence_reference'), '') IS NULL
                OR snapshot->>'revision' IS DISTINCT FROM revision::text
            ))
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout history contains an invalid state transition';
    END IF;

    SELECT state, actor_reference, reason, snapshot
      INTO latest_state, latest_actor, latest_reason, latest_snapshot
      FROM commercial_payout_history
     WHERE payout_id = target_payout_id
     ORDER BY revision DESC
     LIMIT 1;
    IF latest_state IS DISTINCT FROM payout_row.state
        OR latest_actor IS DISTINCT FROM payout_row.actor_reference
        OR latest_reason IS DISTINCT FROM payout_row.reason THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout current state does not match immutable history';
    END IF;
    IF payout_row.state IN ('successful', 'failed') AND (
        latest_snapshot->>'outcome' IS DISTINCT FROM payout_row.state
        OR latest_snapshot->>'provider_reference' IS DISTINCT FROM payout_row.outcome_provider_reference
        OR latest_snapshot->>'evidence_reference' IS DISTINCT FROM payout_row.outcome_evidence_reference
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial payout outcome does not match immutable history';
    END IF;

    RETURN NULL;
END $$;

CREATE CONSTRAINT TRIGGER commercial_payout_parent_history_alignment
    AFTER INSERT OR UPDATE ON commercial_payouts
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_payout_history_alignment_guard();
CREATE CONSTRAINT TRIGGER commercial_payout_history_parent_alignment
    AFTER INSERT ON commercial_payout_history
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_payout_history_alignment_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_payout_history_parent_alignment ON commercial_payout_history;
DROP TRIGGER IF EXISTS commercial_payout_parent_history_alignment ON commercial_payouts;
DROP FUNCTION IF EXISTS cbms_commercial_payout_history_alignment_guard();
SQL);
    }
};
