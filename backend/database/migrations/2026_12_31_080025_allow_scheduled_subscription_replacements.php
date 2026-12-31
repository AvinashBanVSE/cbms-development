<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX commercial_subscription_one_open_base;
CREATE UNIQUE INDEX commercial_subscription_one_pending_base
    ON commercial_subscriptions (family, subject_reference)
    WHERE state = 'pending_activation';
CREATE UNIQUE INDEX commercial_subscription_one_effective_base
    ON commercial_subscriptions (family, subject_reference)
    WHERE state IN ('trial', 'active', 'grace_period', 'suspended');
CREATE FUNCTION cbms_commercial_subscription_term_overlap_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.state IN ('pending_activation', 'trial', 'active', 'grace_period', 'suspended') THEN
        PERFORM pg_advisory_xact_lock(hashtextextended(
            'commercial-subscription:' || NEW.family || ':' || NEW.subject_reference, 0));
        IF EXISTS (
            SELECT 1
              FROM commercial_subscriptions AS existing
             WHERE existing.id <> NEW.id
               AND existing.family = NEW.family
               AND existing.subject_reference = NEW.subject_reference
               AND existing.state IN ('pending_activation', 'trial', 'active', 'grace_period', 'suspended')
               AND tstzrange(existing.effective_from,
                       COALESCE(existing.effective_until, 'infinity'::timestamptz), '[)')
                   && tstzrange(NEW.effective_from,
                       COALESCE(NEW.effective_until, 'infinity'::timestamptz), '[)')
        ) THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial subscription terms overlap';
        END IF;
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER commercial_subscription_term_overlap_guard
    AFTER INSERT OR UPDATE ON commercial_subscriptions
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_commercial_subscription_term_overlap_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS commercial_subscription_one_effective_base;
DROP INDEX IF EXISTS commercial_subscription_one_pending_base;
DROP TRIGGER IF EXISTS commercial_subscription_term_overlap_guard ON commercial_subscriptions;
DROP FUNCTION IF EXISTS cbms_commercial_subscription_term_overlap_guard();
DO $$
BEGIN
    IF EXISTS (
        SELECT 1
          FROM commercial_subscriptions
         WHERE state IN ('pending_activation', 'trial', 'active', 'grace_period', 'suspended')
         GROUP BY family, subject_reference
        HAVING count(*) > 1
    ) THEN
        RAISE EXCEPTION 'Cannot restore the single-open-subscription index while scheduled replacements exist';
    END IF;
END $$;
CREATE UNIQUE INDEX commercial_subscription_one_open_base
    ON commercial_subscriptions (family, subject_reference)
    WHERE state IN ('pending_activation', 'trial', 'active', 'grace_period', 'suspended');
SQL);
    }
};
