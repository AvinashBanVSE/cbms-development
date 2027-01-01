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
        Schema::create('commercial_initial_offer_acceptances', function (Blueprint $table): void {
            $table->uuid('attempt_reference')->primary();
            $table->string('acceptance_reference', 150);
            $table->uuid('actor_reference');
            $table->char('binding_fingerprint', 64);
            $table->jsonb('accepted_binding');
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->foreign('attempt_reference')->references('id')->on('execution_attempts')->restrictOnDelete();
            $table->index(['acceptance_reference', 'actor_reference'], 'commercial_initial_offer_acceptance_actor');
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_initial_offer_acceptances ADD CONSTRAINT commercial_initial_offer_acceptance_shape CHECK (
    binding_fingerprint ~ '^[0-9a-f]{64}$' AND
    jsonb_typeof(accepted_binding) = 'object' AND
    length(btrim(acceptance_reference)) > 0 AND
    length(btrim(reason)) > 0
);
CREATE FUNCTION cbms_commercial_initial_offer_acceptance_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Initial commercial offer acceptance is immutable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_initial_offer_acceptance_immutable
    BEFORE UPDATE OR DELETE ON commercial_initial_offer_acceptances
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_initial_offer_acceptance_guard();
CREATE TRIGGER commercial_initial_offer_acceptance_no_truncate
    BEFORE TRUNCATE ON commercial_initial_offer_acceptances
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_initial_offer_acceptance_guard();
ALTER TABLE commercial_initial_offer_acceptances ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_initial_offer_acceptance_no_truncate ON commercial_initial_offer_acceptances;
DROP TRIGGER IF EXISTS commercial_initial_offer_acceptance_immutable ON commercial_initial_offer_acceptances;
DROP FUNCTION IF EXISTS cbms_commercial_initial_offer_acceptance_guard();
SQL);
        Schema::dropIfExists('commercial_initial_offer_acceptances');
    }
};
