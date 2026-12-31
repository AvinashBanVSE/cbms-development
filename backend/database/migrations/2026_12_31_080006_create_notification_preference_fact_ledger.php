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
        Schema::create('communication_notification_preference_facts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('recipient_account_reference');
            $table->string('account_context_reference', 150);
            $table->string('scope_level', 20);
            $table->string('scope_reference', 150);
            $table->string('value', 10);
            $table->string('evidence_reference', 150);
            $table->unsignedBigInteger('revision');
            $table->uuid('actor_reference');
            $table->string('reason', 500);
            $table->timestampTz('recorded_at', 6);
            $table->foreign('recipient_account_reference')->references('id')->on('user_masters')->restrictOnDelete();
            $table->foreign('actor_reference')->references('id')->on('user_masters')->restrictOnDelete();
            $table->unique(['recipient_account_reference', 'account_context_reference', 'scope_level',
                'scope_reference', 'revision'], 'communication_notification_preference_revision_uq');
            $table->unique(['recipient_account_reference', 'account_context_reference', 'scope_level',
                'scope_reference', 'evidence_reference'], 'communication_notification_preference_evidence_uq');
            $table->index(['recipient_account_reference', 'account_context_reference', 'scope_level', 'scope_reference', 'revision'],
                'communication_notification_preference_scope_idx');
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_preference_facts ADD CONSTRAINT communication_notification_preference_fact_shape CHECK (
    length(btrim(account_context_reference)) BETWEEN 1 AND 150 AND
    scope_level IN ('global','module','resource','event','purpose','channel','event_channel') AND
    length(btrim(scope_reference)) BETWEEN 1 AND 150 AND value IN ('inherit','allow','disable') AND
    length(btrim(evidence_reference)) BETWEEN 1 AND 150 AND revision > 0 AND
    length(btrim(reason)) BETWEEN 1 AND 500
);
CREATE FUNCTION cbms_notification_preference_fact_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Notification preference facts are append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_notification_preference_facts_immutable BEFORE UPDATE OR DELETE
    ON communication_notification_preference_facts FOR EACH ROW EXECUTE FUNCTION cbms_notification_preference_fact_guard();
CREATE TRIGGER communication_notification_preference_facts_no_truncate BEFORE TRUNCATE
    ON communication_notification_preference_facts FOR EACH STATEMENT EXECUTE FUNCTION cbms_notification_preference_fact_guard();
ALTER TABLE communication_notification_preference_facts ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS communication_notification_preference_facts_no_truncate ON communication_notification_preference_facts;
DROP TRIGGER IF EXISTS communication_notification_preference_facts_immutable ON communication_notification_preference_facts;
DROP FUNCTION IF EXISTS cbms_notification_preference_fact_guard();
SQL);
        Schema::dropIfExists('communication_notification_preference_facts');
    }
};
