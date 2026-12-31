<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE business_presentation_setting_revisions (
    scope_id uuid NOT NULL,
    scope_kind varchar(20) NOT NULL CHECK (scope_kind IN ('provider', 'organization', 'distributor', 'shop')),
    setting_key varchar(100) NOT NULL CHECK (setting_key IN (
        'platform.date_display_format', 'platform.time_display_format', 'platform.week_start_day'
    )),
    revision bigint NOT NULL CHECK (revision > 0),
    previous_revision bigint GENERATED ALWAYS AS (NULLIF(revision - 1, 0)) STORED,
    definition_version bigint NOT NULL CHECK (definition_version > 0),
    value jsonb NOT NULL CHECK (jsonb_typeof(value) = 'string'),
    override_eligible boolean NOT NULL CHECK (override_eligible),
    attempt_id uuid NOT NULL,
    attempt_owner varchar(100) GENERATED ALWAYS AS ('configuration') STORED,
    attempt_context varchar(100) GENERATED ALWAYS AS (scope_id::text) STORED,
    actor_reference uuid NOT NULL,
    reason varchar(500) NOT NULL CHECK (length(btrim(reason)) > 0 AND reason !~ '[[:cntrl:]]'),
    recorded_at timestamptz NOT NULL,
    PRIMARY KEY (scope_id, scope_kind, setting_key, revision),
    UNIQUE (attempt_id, scope_id, scope_kind, setting_key),
    FOREIGN KEY (scope_id, scope_kind) REFERENCES business_entities (id, kind) ON DELETE RESTRICT,
    FOREIGN KEY (attempt_id, attempt_owner, attempt_context)
        REFERENCES execution_attempts (id, owner, context_key) ON DELETE RESTRICT,
    FOREIGN KEY (scope_id, scope_kind, setting_key, previous_revision)
        REFERENCES business_presentation_setting_revisions (scope_id, scope_kind, setting_key, revision) ON DELETE RESTRICT
);
CREATE FUNCTION cbms_business_presentation_setting_require_audit() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM execution_attempts attempt
        JOIN mandatory_audit audit ON audit.attempt_id = attempt.id
        WHERE attempt.id = NEW.attempt_id AND attempt.status = 'committed'
          AND attempt.operation = 'configuration.update'
          AND audit.owner = attempt.owner
          AND audit.event = attempt.operation AND audit.actor_key = NEW.actor_reference::text
          AND audit.context_key = NEW.scope_id::text
    ) THEN
        RAISE EXCEPTION 'Business presentation setting requires committed audit evidence';
    END IF;
    RETURN NULL;
END
$$;
CREATE CONSTRAINT TRIGGER business_presentation_setting_require_audit
    AFTER INSERT ON business_presentation_setting_revisions
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_business_presentation_setting_require_audit();
ALTER TABLE business_presentation_setting_revisions ENABLE ROW LEVEL SECURITY;
CREATE FUNCTION cbms_business_presentation_setting_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Business presentation setting revisions are append only';
END
$$;
CREATE TRIGGER business_presentation_setting_no_change
    BEFORE UPDATE OR DELETE ON business_presentation_setting_revisions
    FOR EACH ROW EXECUTE FUNCTION cbms_business_presentation_setting_immutable();
CREATE TRIGGER business_presentation_setting_no_truncate
    BEFORE TRUNCATE ON business_presentation_setting_revisions
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_business_presentation_setting_immutable();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE business_presentation_setting_revisions;
DROP FUNCTION cbms_business_presentation_setting_immutable();
DROP FUNCTION cbms_business_presentation_setting_require_audit();
SQL);
    }
};
