<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The original NOT VALID checks remain for historical compatibility. These additive
        // checks make SQL UNKNOWN fail for new or changed rows without rewriting stored history.
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_delivery_attempts
    ADD CONSTRAINT communication_notification_attempt_sender_shape_not_null CHECK (
        (((route_reference IS NULL AND sender_identity_reference IS NULL)
            OR (route_reference IS NOT NULL AND length(btrim(sender_identity_reference)) > 0)) IS TRUE)
    ) NOT VALID;

ALTER TABLE communication_notification_delivery_attempts
    ADD CONSTRAINT communication_notification_attempt_credential_shape_not_null CHECK (
        (((route_reference IS NULL AND credential_reference IS NULL)
            OR (route_reference IS NOT NULL AND credential_reference IS NOT NULL
                AND length(btrim(credential_reference)) > 0)) IS TRUE)
    ) NOT VALID;

ALTER TABLE communication_notification_delivery_attempts
    ADD CONSTRAINT communication_notification_attempt_route_context_shape_not_null CHECK (
        (((route_reference IS NULL AND route_context_kind IS NULL AND route_context_id IS NULL)
            OR (route_reference IS NOT NULL AND route_context_kind IS NOT NULL
                AND route_context_kind IN ('main', 'provider', 'customer')
                AND route_context_id IS NOT NULL)) IS TRUE)
    ) NOT VALID;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_delivery_attempts
    DROP CONSTRAINT IF EXISTS communication_notification_attempt_route_context_shape_not_null;
ALTER TABLE communication_notification_delivery_attempts
    DROP CONSTRAINT IF EXISTS communication_notification_attempt_credential_shape_not_null;
ALTER TABLE communication_notification_delivery_attempts
    DROP CONSTRAINT IF EXISTS communication_notification_attempt_sender_shape_not_null;
SQL);
    }
};
