<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE main_portal_presentation_setting_revisions (
    portal_id uuid NOT NULL REFERENCES main_portal_identity (id) ON DELETE RESTRICT,
    setting_key varchar(100) NOT NULL CHECK (setting_key IN (
        'platform.date_display_format', 'platform.time_display_format', 'platform.week_start_day'
    )),
    revision bigint NOT NULL CHECK (revision > 0),
    previous_revision bigint GENERATED ALWAYS AS (NULLIF(revision - 1, 0)) STORED,
    definition_version bigint NOT NULL CHECK (definition_version > 0),
    value jsonb NOT NULL CHECK (jsonb_typeof(value) = 'string'),
    attempt_id uuid NOT NULL,
    attempt_owner varchar(100) GENERATED ALWAYS AS ('configuration') STORED,
    attempt_context varchar(100) GENERATED ALWAYS AS (portal_id::text) STORED,
    actor_reference uuid NOT NULL,
    reason varchar(500) NOT NULL CHECK (length(btrim(reason)) > 0 AND reason !~ '[[:cntrl:]]'),
    recorded_at timestamptz NOT NULL,
    PRIMARY KEY (portal_id, setting_key, revision),
    UNIQUE (attempt_id, portal_id, setting_key),
    FOREIGN KEY (attempt_id, attempt_owner, attempt_context)
        REFERENCES execution_attempts (id, owner, context_key) ON DELETE RESTRICT,
    FOREIGN KEY (portal_id, setting_key, previous_revision)
        REFERENCES main_portal_presentation_setting_revisions (portal_id, setting_key, revision) ON DELETE RESTRICT
);
CREATE FUNCTION cbms_main_portal_presentation_setting_require_audit() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM execution_attempts attempt
        JOIN mandatory_audit audit ON audit.attempt_id = attempt.id
        WHERE attempt.id = NEW.attempt_id AND attempt.status = 'committed'
          AND attempt.operation = 'configuration.update'
          AND audit.event = attempt.operation AND audit.actor_key = NEW.actor_reference::text
    ) THEN
        RAISE EXCEPTION 'Main Portal presentation setting requires committed audit evidence';
    END IF;
    RETURN NULL;
END
$$;
CREATE CONSTRAINT TRIGGER main_portal_presentation_setting_require_audit
    AFTER INSERT ON main_portal_presentation_setting_revisions
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
    EXECUTE FUNCTION cbms_main_portal_presentation_setting_require_audit();
ALTER TABLE main_portal_presentation_setting_revisions ENABLE ROW LEVEL SECURITY;
CREATE FUNCTION cbms_main_portal_presentation_setting_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Main Portal presentation setting revisions are append only';
END
$$;
CREATE TRIGGER main_portal_presentation_setting_no_change
    BEFORE UPDATE OR DELETE ON main_portal_presentation_setting_revisions
    FOR EACH ROW EXECUTE FUNCTION cbms_main_portal_presentation_setting_immutable();
CREATE TRIGGER main_portal_presentation_setting_no_truncate
    BEFORE TRUNCATE ON main_portal_presentation_setting_revisions
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_main_portal_presentation_setting_immutable();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE main_portal_presentation_setting_revisions;
DROP FUNCTION cbms_main_portal_presentation_setting_immutable();
DROP FUNCTION cbms_main_portal_presentation_setting_require_audit();
SQL);
    }
};
