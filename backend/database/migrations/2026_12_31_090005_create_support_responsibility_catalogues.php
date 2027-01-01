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
        Schema::create('support_service_desk_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('desk_reference', 150);
            $table->uuid('provider_reference');
            $table->unsignedBigInteger('revision');
            $table->string('state', 20);
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->unique(['desk_reference', 'revision'], 'support_service_desk_revision_uq');
            $table->index(['provider_reference', 'desk_reference', 'revision'], 'support_service_desk_owner_idx');
        });
        Schema::create('support_service_queue_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('desk_reference', 150);
            $table->string('queue_reference', 150);
            $table->unsignedBigInteger('revision');
            $table->string('state', 20);
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->unique(['desk_reference', 'queue_reference', 'revision'], 'support_service_queue_revision_uq');
        });
        Schema::table('support_ticket_responsibilities', function (Blueprint $table): void {
            $table->string('assignment_eligibility_evidence_reference', 255)->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE support_service_desk_versions ADD CONSTRAINT support_service_desk_version_shape CHECK (
    revision > 0 AND state IN ('active', 'retired') AND length(btrim(desk_reference)) > 0 AND
    length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
);
ALTER TABLE support_service_queue_versions ADD CONSTRAINT support_service_queue_version_shape CHECK (
    revision > 0 AND state IN ('active', 'retired') AND length(btrim(desk_reference)) > 0 AND
    length(btrim(queue_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
);
ALTER TABLE support_ticket_responsibilities ADD CONSTRAINT support_responsibility_eligibility_evidence_shape CHECK (
    assignment_eligibility_evidence_reference IS NULL OR length(btrim(assignment_eligibility_evidence_reference)) > 0
);
CREATE FUNCTION cbms_support_responsibility_catalogue_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Support responsibility catalogue versions are append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER support_service_desk_versions_immutable BEFORE UPDATE OR DELETE
    ON support_service_desk_versions FOR EACH ROW EXECUTE FUNCTION cbms_support_responsibility_catalogue_guard();
CREATE TRIGGER support_service_desk_versions_no_truncate BEFORE TRUNCATE
    ON support_service_desk_versions FOR EACH STATEMENT EXECUTE FUNCTION cbms_support_responsibility_catalogue_guard();
CREATE TRIGGER support_service_queue_versions_immutable BEFORE UPDATE OR DELETE
    ON support_service_queue_versions FOR EACH ROW EXECUTE FUNCTION cbms_support_responsibility_catalogue_guard();
CREATE TRIGGER support_service_queue_versions_no_truncate BEFORE TRUNCATE
    ON support_service_queue_versions FOR EACH STATEMENT EXECUTE FUNCTION cbms_support_responsibility_catalogue_guard();
ALTER TABLE support_service_desk_versions ENABLE ROW LEVEL SECURITY;
ALTER TABLE support_service_queue_versions ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS support_service_queue_versions_no_truncate ON support_service_queue_versions;
DROP TRIGGER IF EXISTS support_service_queue_versions_immutable ON support_service_queue_versions;
DROP TRIGGER IF EXISTS support_service_desk_versions_no_truncate ON support_service_desk_versions;
DROP TRIGGER IF EXISTS support_service_desk_versions_immutable ON support_service_desk_versions;
DROP FUNCTION IF EXISTS cbms_support_responsibility_catalogue_guard();
ALTER TABLE support_ticket_responsibilities DROP CONSTRAINT IF EXISTS support_responsibility_eligibility_evidence_shape;
SQL);
        Schema::table('support_ticket_responsibilities', function (Blueprint $table): void {
            $table->dropColumn('assignment_eligibility_evidence_reference');
        });
        Schema::dropIfExists('support_service_queue_versions');
        Schema::dropIfExists('support_service_desk_versions');
    }
};
