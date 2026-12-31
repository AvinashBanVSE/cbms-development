<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communication_notification_inbox_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('delivery_id')->unique();
            $table->uuid('source_occurrence_id');
            $table->uuid('policy_version_id');
            $table->string('recipient_reference', 150);
            $table->string('recipient_context_kind', 100);
            $table->string('recipient_context_reference', 150);
            $table->string('recipient_eligibility_evidence_reference', 150);
            $table->string('purpose', 100);
            $table->string('template_identity', 150);
            $table->unsignedBigInteger('template_version');
            $table->string('language', 150);
            $table->string('content_format', 150);
            $table->text('content');
            $table->char('content_digest', 64);
            $table->string('persisted_by', 150);
            $table->string('reason', 500);
            $table->timestampTz('persisted_at', 6);
            $table->foreign(['delivery_id', 'recipient_reference'], 'comm_inbox_delivery_recipient_fk')
                ->references(['id', 'recipient_reference'])->on('communication_notification_deliveries')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_inbox_items ADD CONSTRAINT notification_inbox_item_shape CHECK (
    template_version > 0 AND content <> '' AND content_digest ~ '^[a-f0-9]{64}$' AND
    length(btrim(recipient_reference)) > 0 AND recipient_context_kind ~ '^[a-z][a-z0-9_.-]{0,99}$' AND
    length(btrim(recipient_context_reference)) > 0 AND
    recipient_eligibility_evidence_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$' AND length(btrim(purpose)) > 0 AND
    length(btrim(template_identity)) > 0 AND length(btrim(language)) > 0 AND
    length(btrim(content_format)) > 0 AND length(btrim(persisted_by)) > 0 AND length(btrim(reason)) > 0
);
CREATE FUNCTION cbms_notification_inbox_item_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'TRUNCATE' THEN RAISE EXCEPTION 'Notification inbox content is immutable'; END IF;
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Notification inbox content is immutable'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_notification_inbox_items_immutable BEFORE UPDATE OR DELETE
    ON communication_notification_inbox_items FOR EACH ROW EXECUTE FUNCTION cbms_notification_inbox_item_immutable();
CREATE TRIGGER communication_notification_inbox_items_no_truncate BEFORE TRUNCATE
    ON communication_notification_inbox_items FOR EACH STATEMENT EXECUTE FUNCTION cbms_notification_inbox_item_immutable();
ALTER TABLE communication_notification_inbox_items ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Notification inbox content requires governed retention and cannot be dropped.');
    }
};
