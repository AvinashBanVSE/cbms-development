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
        Schema::create('communication_notification_consent_facts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('recipient_account_reference', 150);
            $table->string('account_context_reference', 150);
            $table->string('business_context_reference', 150)->nullable();
            $table->string('sender_identity_reference', 150)->nullable();
            $table->string('purpose', 100)->nullable();
            $table->string('channel', 100)->nullable();
            $table->string('endpoint_reference', 150)->nullable();
            $table->string('statement_version', 150)->nullable();
            $table->string('operation', 10);
            $table->timestampTz('effective_at', 6);
            $table->timestampTz('valid_until', 6)->nullable();
            $table->string('source_reference', 150);
            $table->string('evidence_reference', 150);
            $table->timestampTz('recorded_at', 6);
            $table->index(['recipient_account_reference', 'account_context_reference', 'effective_at'], 'communication_notification_consent_scope_idx');
            $table->unique(['recipient_account_reference', 'account_context_reference', 'source_reference', 'evidence_reference'], 'communication_notification_consent_evidence_uq');
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_consent_facts ADD CONSTRAINT communication_notification_consent_fact_shape CHECK (
    length(btrim(recipient_account_reference)) BETWEEN 1 AND 150 AND
    length(btrim(account_context_reference)) BETWEEN 1 AND 150 AND
    (business_context_reference IS NULL OR length(btrim(business_context_reference)) BETWEEN 1 AND 150) AND
    (sender_identity_reference IS NULL OR length(btrim(sender_identity_reference)) BETWEEN 1 AND 150) AND
    (purpose IS NULL OR length(btrim(purpose)) BETWEEN 1 AND 100) AND
    (channel IS NULL OR length(btrim(channel)) BETWEEN 1 AND 100) AND
    (endpoint_reference IS NULL OR length(btrim(endpoint_reference)) BETWEEN 1 AND 150) AND
    (statement_version IS NULL OR length(btrim(statement_version)) BETWEEN 1 AND 150) AND
    operation IN ('granted', 'withdrawn') AND
    length(btrim(source_reference)) BETWEEN 1 AND 150 AND length(btrim(evidence_reference)) BETWEEN 1 AND 150 AND
    (valid_until IS NULL OR valid_until > effective_at) AND
    (operation = 'withdrawn' OR (
        business_context_reference IS NOT NULL AND sender_identity_reference IS NOT NULL AND purpose IS NOT NULL AND
        channel IS NOT NULL AND endpoint_reference IS NOT NULL AND statement_version IS NOT NULL
    )) AND (operation <> 'withdrawn' OR valid_until IS NULL)
);
CREATE FUNCTION cbms_notification_consent_fact_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Notification consent facts are append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_notification_consent_facts_immutable BEFORE UPDATE OR DELETE
    ON communication_notification_consent_facts FOR EACH ROW EXECUTE FUNCTION cbms_notification_consent_fact_guard();
CREATE TRIGGER communication_notification_consent_facts_no_truncate BEFORE TRUNCATE
    ON communication_notification_consent_facts FOR EACH STATEMENT EXECUTE FUNCTION cbms_notification_consent_fact_guard();
ALTER TABLE communication_notification_consent_facts ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS communication_notification_consent_facts_no_truncate ON communication_notification_consent_facts;
DROP TRIGGER IF EXISTS communication_notification_consent_facts_immutable ON communication_notification_consent_facts;
DROP FUNCTION IF EXISTS cbms_notification_consent_fact_guard();
SQL);
        Schema::dropIfExists('communication_notification_consent_facts');
    }
};
