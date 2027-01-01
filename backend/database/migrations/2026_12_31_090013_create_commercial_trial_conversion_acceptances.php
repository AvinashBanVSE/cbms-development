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
        Schema::create('commercial_trial_conversion_acceptances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('trial_subscription_id');
            $table->unsignedBigInteger('trial_revision');
            $table->char('trial_terms_fingerprint', 64);
            $table->char('replacement_terms_fingerprint', 64);
            $table->uuid('actor_reference');
            $table->string('acceptance_reference', 150);
            $table->char('binding_fingerprint', 64);
            $table->jsonb('accepted_binding');
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->foreign('trial_subscription_id')->references('id')->on('commercial_subscriptions')
                ->restrictOnDelete();
            $table->unique(['trial_subscription_id', 'acceptance_reference'],
                'commercial_trial_conversion_acceptance_reference');
            $table->index(['trial_subscription_id', 'trial_revision'], 'commercial_trial_conversion_acceptance_trial');
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_trial_conversion_acceptances ADD CONSTRAINT commercial_trial_conversion_acceptance_shape CHECK (
    trial_revision > 0 AND
    trial_terms_fingerprint ~ '^[0-9a-f]{64}$' AND
    replacement_terms_fingerprint ~ '^[0-9a-f]{64}$' AND
    binding_fingerprint ~ '^[0-9a-f]{64}$' AND
    jsonb_typeof(accepted_binding) = 'object' AND
    length(btrim(acceptance_reference)) > 0 AND
    length(btrim(reason)) > 0
);
CREATE FUNCTION cbms_commercial_trial_conversion_acceptance_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Commercial Trial conversion acceptance is immutable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_trial_conversion_acceptance_immutable
    BEFORE UPDATE OR DELETE ON commercial_trial_conversion_acceptances
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_trial_conversion_acceptance_guard();
CREATE TRIGGER commercial_trial_conversion_acceptance_no_truncate
    BEFORE TRUNCATE ON commercial_trial_conversion_acceptances
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_trial_conversion_acceptance_guard();
ALTER TABLE commercial_trial_conversion_acceptances ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_trial_conversion_acceptance_no_truncate ON commercial_trial_conversion_acceptances;
DROP TRIGGER IF EXISTS commercial_trial_conversion_acceptance_immutable ON commercial_trial_conversion_acceptances;
DROP FUNCTION IF EXISTS cbms_commercial_trial_conversion_acceptance_guard();
SQL);
        Schema::dropIfExists('commercial_trial_conversion_acceptances');
    }
};
