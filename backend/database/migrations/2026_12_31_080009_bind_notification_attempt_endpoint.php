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
        DB::statement('ALTER TABLE communication_notification_deliveries ADD CONSTRAINT comm_notif_delivery_id_recipient_uq UNIQUE (id, recipient_reference)');
        DB::statement('ALTER TABLE communication_notification_delivery_attempts ADD CONSTRAINT comm_notif_attempt_id_delivery_uq UNIQUE (id, delivery_id)');
        Schema::create('communication_notification_attempt_endpoint_bindings', function (Blueprint $table): void {
            $table->uuid('attempt_id')->primary();
            $table->uuid('delivery_id');
            $table->string('recipient_reference', 150);
            $table->string('endpoint_reference', 150);
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('recorded_at', 6);
            $table->foreign(['attempt_id', 'delivery_id'], 'comm_notif_attempt_endpoint_attempt_fk')
                ->references(['id', 'delivery_id'])->on('communication_notification_delivery_attempts')->restrictOnDelete();
            $table->foreign(['delivery_id', 'recipient_reference'], 'comm_notif_attempt_endpoint_delivery_fk')
                ->references(['id', 'recipient_reference'])->on('communication_notification_deliveries')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_attempt_endpoint_bindings ADD CONSTRAINT comm_notif_attempt_endpoint_shape CHECK (
    endpoint_reference ~ '^email-endpoint\.[a-f0-9]{64}$' AND
    length(btrim(recipient_reference)) > 0 AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
);
CREATE FUNCTION cbms_notification_attempt_endpoint_binding_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Notification attempt endpoint bindings are append only'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_notification_attempt_endpoint_binding_immutable
    BEFORE UPDATE OR DELETE ON communication_notification_attempt_endpoint_bindings
    FOR EACH ROW EXECUTE FUNCTION cbms_notification_attempt_endpoint_binding_guard();
CREATE TRIGGER communication_notification_attempt_endpoint_binding_no_truncate
    BEFORE TRUNCATE ON communication_notification_attempt_endpoint_bindings
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_notification_attempt_endpoint_binding_guard();
ALTER TABLE communication_notification_attempt_endpoint_bindings ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS communication_notification_attempt_endpoint_binding_no_truncate ON communication_notification_attempt_endpoint_bindings;
DROP TRIGGER IF EXISTS communication_notification_attempt_endpoint_binding_immutable ON communication_notification_attempt_endpoint_bindings;
DROP FUNCTION IF EXISTS cbms_notification_attempt_endpoint_binding_guard();
SQL);
        Schema::dropIfExists('communication_notification_attempt_endpoint_bindings');
        DB::statement('ALTER TABLE communication_notification_delivery_attempts DROP CONSTRAINT IF EXISTS comm_notif_attempt_id_delivery_uq');
        DB::statement('ALTER TABLE communication_notification_deliveries DROP CONSTRAINT IF EXISTS comm_notif_delivery_id_recipient_uq');
    }
};
