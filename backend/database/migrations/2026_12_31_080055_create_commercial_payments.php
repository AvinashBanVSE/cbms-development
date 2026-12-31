<?php

declare(strict_types=1);

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('payment_attempt_id')->unique('commercial_payment_attempt_identity');
            $table->string('context_reference', 150);
            $table->string('commercial_account_reference', 150);
            $table->uuid('invoice_id');
            $table->string('method_reference', 150);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('provider_reference', 150);
            $table->string('evidence_reference', 150);
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->foreign('payment_attempt_id')->references('id')->on('commercial_payment_attempts')->restrictOnDelete();
            $table->foreign('invoice_id')->references('id')->on('commercial_invoices')->restrictOnDelete();
        });

        foreach (DB::table('commercial_payment_attempts')->whereIn('state', ['successful', 'reversed_refunded'])
            ->orderBy('id')->get() as $attempt) {
            $invoice = DB::table('commercial_invoices')->where('id', $attempt->invoice_id)->first();
            $outcome = DB::table('commercial_payment_attempt_history')->where('attempt_id', $attempt->id)
                ->where('state', 'successful')->orderBy('revision')->first();
            if ($invoice === null || $outcome === null) {
                throw new RuntimeException('Successful payment attempt evidence is incomplete during Payment migration.');
            }
            DB::table('commercial_payments')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'payment_attempt_id' => $attempt->id,
                'context_reference' => $attempt->context_reference,
                'commercial_account_reference' => $invoice->commercial_account_reference,
                'invoice_id' => $attempt->invoice_id,
                'method_reference' => $attempt->method_reference,
                'amount_minor' => $attempt->amount_minor,
                'currency' => $attempt->currency,
                'provider_reference' => $attempt->outcome_provider_reference,
                'evidence_reference' => $attempt->outcome_evidence_reference,
                'actor_reference' => $outcome->actor_reference,
                'reason' => $outcome->reason,
                'created_at' => $outcome->recorded_at,
            ]);
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_payments ADD CONSTRAINT commercial_payment_shape CHECK (
    amount_minor > 0 AND currency = 'INR' AND
    length(btrim(context_reference)) > 0 AND length(btrim(commercial_account_reference)) > 0 AND
    length(btrim(method_reference)) > 0 AND length(btrim(provider_reference)) > 0 AND
    length(btrim(evidence_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND
    length(btrim(reason)) > 0
);
CREATE FUNCTION cbms_validate_commercial_payment() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    source commercial_payment_attempts%ROWTYPE;
    invoice commercial_invoices%ROWTYPE;
BEGIN
    SELECT * INTO STRICT source FROM commercial_payment_attempts
        WHERE id = NEW.payment_attempt_id FOR SHARE;
    SELECT * INTO STRICT invoice FROM commercial_invoices WHERE id = NEW.invoice_id FOR SHARE;
    IF source.state NOT IN ('successful', 'reversed_refunded') OR source.invoice_id <> NEW.invoice_id
        OR source.context_reference <> NEW.context_reference
        OR source.method_reference <> NEW.method_reference
        OR source.amount_minor <> NEW.amount_minor OR source.currency <> NEW.currency
        OR source.outcome_provider_reference <> NEW.provider_reference
        OR source.outcome_evidence_reference <> NEW.evidence_reference
        OR invoice.context_reference <> NEW.context_reference
        OR invoice.commercial_account_reference <> NEW.commercial_account_reference
        OR invoice.currency <> NEW.currency
        OR NOT EXISTS (SELECT 1 FROM commercial_payment_attempt_history AS outcome
            WHERE outcome.attempt_id = source.id AND outcome.state = 'successful'
              AND outcome.actor_reference = NEW.actor_reference AND outcome.reason = NEW.reason
              AND outcome.snapshot->>'provider_reference' = NEW.provider_reference
              AND outcome.snapshot->>'evidence_reference' = NEW.evidence_reference)
    THEN RAISE EXCEPTION 'Commercial payment evidence binding is unavailable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_payment_evidence_binding
    BEFORE INSERT ON commercial_payments
    FOR EACH ROW EXECUTE FUNCTION cbms_validate_commercial_payment();
CREATE FUNCTION cbms_commercial_payment_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Commercial payment records are immutable';
END $$;
CREATE TRIGGER commercial_payment_immutable
    BEFORE UPDATE OR DELETE ON commercial_payments
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_payment_guard();
CREATE TRIGGER commercial_payment_no_truncate
    BEFORE TRUNCATE ON commercial_payments
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_payment_guard();
ALTER TABLE commercial_payments ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_payment_no_truncate ON commercial_payments;
DROP TRIGGER IF EXISTS commercial_payment_immutable ON commercial_payments;
DROP TRIGGER IF EXISTS commercial_payment_evidence_binding ON commercial_payments;
DROP FUNCTION IF EXISTS cbms_commercial_payment_guard();
DROP FUNCTION IF EXISTS cbms_validate_commercial_payment();
SQL);
        Schema::dropIfExists('commercial_payments');
    }
};
