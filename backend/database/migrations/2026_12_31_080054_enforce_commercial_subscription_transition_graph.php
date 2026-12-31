<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_guard_commercial_subscription_transition() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.state IS DISTINCT FROM OLD.state AND (
        NEW.revision <> OLD.revision + 1 OR NOT (
            (OLD.state = 'pending_activation' AND NEW.state IN ('trial', 'active', 'cancelled', 'expired')) OR
            (OLD.state = 'trial' AND NEW.state IN ('active', 'grace_period', 'suspended', 'cancelled', 'expired')) OR
            (OLD.state = 'active' AND NEW.state IN ('grace_period', 'suspended', 'cancelled', 'expired')) OR
            (OLD.state = 'grace_period' AND NEW.state IN ('suspended', 'cancelled', 'expired')) OR
            (OLD.state = 'suspended' AND NEW.state IN ('trial', 'active', 'grace_period', 'cancelled', 'expired'))
        )
    ) THEN
        RAISE EXCEPTION 'Commercial subscription transition is unavailable';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_subscription_transition_guard
    BEFORE UPDATE ON commercial_subscriptions
    FOR EACH ROW EXECUTE FUNCTION cbms_guard_commercial_subscription_transition();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_subscription_transition_guard ON commercial_subscriptions;
DROP FUNCTION IF EXISTS cbms_guard_commercial_subscription_transition();
SQL);
    }
};
