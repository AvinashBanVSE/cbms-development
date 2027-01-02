<?php

declare(strict_types=1);

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_payments
    ADD COLUMN state varchar(30) NOT NULL DEFAULT 'successful',
    ADD COLUMN revision bigint NOT NULL DEFAULT 1,
    ADD COLUMN updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp();
CREATE TABLE commercial_payment_history (
    id uuid PRIMARY KEY,
    payment_id uuid NOT NULL REFERENCES commercial_payments(id) ON DELETE RESTRICT,
    revision bigint NOT NULL,
    state varchar(30) NOT NULL,
    actor_reference varchar(150) NOT NULL,
    reason varchar(500) NOT NULL,
    snapshot jsonb NOT NULL,
    recorded_at timestamptz(6) NOT NULL,
    CONSTRAINT commercial_payment_lifecycle_history_identity UNIQUE (payment_id, revision),
    CONSTRAINT commercial_payment_history_shape CHECK (
        revision > 0 AND state IN ('successful', 'reversed_refunded') AND
        jsonb_typeof(snapshot) = 'object' AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
    )
);
ALTER TABLE commercial_payments ADD CONSTRAINT commercial_payment_lifecycle_shape CHECK (
    state IN ('successful', 'reversed_refunded') AND revision > 0 AND
    (state = 'successful' AND revision = 1 OR state = 'reversed_refunded' AND revision = 2)
);
DROP TRIGGER commercial_payment_immutable ON commercial_payments;
CREATE FUNCTION cbms_commercial_payment_transition_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF ROW(OLD.id, OLD.payment_attempt_id, OLD.context_reference, OLD.commercial_account_reference,
           OLD.invoice_id, OLD.method_reference, OLD.amount_minor, OLD.currency, OLD.provider_reference,
           OLD.evidence_reference, OLD.created_at)
       IS DISTINCT FROM ROW(NEW.id, NEW.payment_attempt_id, NEW.context_reference,
           NEW.commercial_account_reference, NEW.invoice_id, NEW.method_reference, NEW.amount_minor,
           NEW.currency, NEW.provider_reference, NEW.evidence_reference, NEW.created_at)
       OR OLD.state <> 'successful' OR NEW.state <> 'reversed_refunded'
       OR NEW.revision <> OLD.revision + 1 THEN
        RAISE EXCEPTION 'Commercial payment transition is unavailable';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_payment_transition_guard
    BEFORE UPDATE ON commercial_payments
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_payment_transition_guard();
CREATE FUNCTION cbms_commercial_payment_lifecycle_history_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Commercial payment history is append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_payment_history_immutable
    BEFORE UPDATE OR DELETE ON commercial_payment_history
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_payment_lifecycle_history_guard();
CREATE TRIGGER commercial_payment_history_no_truncate
    BEFORE TRUNCATE ON commercial_payment_history
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_payment_lifecycle_history_guard();
ALTER TABLE commercial_payment_history ENABLE ROW LEVEL SECURITY;
SQL);

        foreach (DB::table('commercial_payments as payments')
            ->join('commercial_payment_attempts as attempts', 'attempts.id', '=', 'payments.payment_attempt_id')
            ->orderBy('payments.id')->get([
                'payments.id', 'payments.payment_attempt_id', 'payments.created_at',
                'attempts.state as attempt_state', 'attempts.actor_reference as attempt_actor',
                'attempts.reason as attempt_reason', 'attempts.updated_at as attempt_updated_at',
            ]) as $payment) {
            $successful = DB::table('commercial_payment_attempt_history')->where('attempt_id', $payment->payment_attempt_id)
                ->where('state', 'successful')->orderBy('revision')->first();
            if ($successful === null) {
                throw new RuntimeException('Commercial Payment has no successful outcome history.');
            }
            $paymentId = CanonicalIdentifier::fromString($payment->id);
            $successSnapshot = json_decode($successful->snapshot, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($successSnapshot) || array_is_list($successSnapshot)) {
                throw new RuntimeException('Commercial Payment outcome history is unavailable.');
            }
            $successSnapshot['payment_id'] = $paymentId->value;
            $successSnapshot['event'] = 'successful_payment';
            $successSnapshot['revision'] = 1;
            DB::table('commercial_payment_history')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'payment_id' => $paymentId->value,
                'revision' => 1,
                'state' => 'successful',
                'actor_reference' => $successful->actor_reference,
                'reason' => $successful->reason,
                'snapshot' => json_encode($successSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'recorded_at' => $successful->recorded_at,
            ]);
            if ($payment->attempt_state !== 'reversed_refunded') {
                continue;
            }
            $reversed = DB::table('commercial_payment_attempt_history')->where('attempt_id', $payment->payment_attempt_id)
                ->where('state', 'reversed_refunded')->orderByDesc('revision')->first();
            if ($reversed === null) {
                throw new RuntimeException('Reversed commercial Payment has no reversal history.');
            }
            $reversalSnapshot = json_decode($reversed->snapshot, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($reversalSnapshot) || array_is_list($reversalSnapshot)) {
                throw new RuntimeException('Commercial Payment reversal history is unavailable.');
            }
            $reversalSnapshot['payment_id'] = $paymentId->value;
            $reversalSnapshot['event'] = 'full_payment_reversal';
            $reversalSnapshot['revision'] = 2;
            DB::table('commercial_payment_history')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'payment_id' => $paymentId->value,
                'revision' => 2,
                'state' => 'reversed_refunded',
                'actor_reference' => $reversed->actor_reference,
                'reason' => $reversed->reason,
                'snapshot' => json_encode($reversalSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'recorded_at' => $reversed->recorded_at,
            ]);
            DB::table('commercial_payments')->where('id', $paymentId->value)->update([
                'state' => 'reversed_refunded',
                'revision' => 2,
                'actor_reference' => $payment->attempt_actor,
                'reason' => $payment->attempt_reason,
                'updated_at' => $payment->attempt_updated_at,
            ]);
        }

        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_check_commercial_payment_history_current() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM commercial_payment_history
        WHERE payment_id = NEW.id AND revision = NEW.revision AND state = NEW.state)
    THEN RAISE EXCEPTION 'Commercial Payment history is unavailable'; END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER commercial_payment_history_current_guard
    AFTER INSERT OR UPDATE ON commercial_payments
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION cbms_check_commercial_payment_history_current();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_payment_history_no_truncate ON commercial_payment_history;
DROP TRIGGER IF EXISTS commercial_payment_history_immutable ON commercial_payment_history;
DROP FUNCTION IF EXISTS cbms_commercial_payment_lifecycle_history_guard();
DROP TRIGGER IF EXISTS commercial_payment_transition_guard ON commercial_payments;
DROP TRIGGER IF EXISTS commercial_payment_history_current_guard ON commercial_payments;
DROP FUNCTION IF EXISTS cbms_commercial_payment_transition_guard();
DROP FUNCTION IF EXISTS cbms_check_commercial_payment_history_current();
ALTER TABLE commercial_payments DROP CONSTRAINT IF EXISTS commercial_payment_lifecycle_shape;
DROP TABLE IF EXISTS commercial_payment_history;
ALTER TABLE commercial_payments
    DROP COLUMN IF EXISTS state,
    DROP COLUMN IF EXISTS revision,
    DROP COLUMN IF EXISTS updated_at;
CREATE TRIGGER commercial_payment_immutable
    BEFORE UPDATE OR DELETE ON commercial_payments
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_payment_guard();
SQL);
    }
};
