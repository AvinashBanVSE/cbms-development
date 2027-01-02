<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Historical attempts cannot be backfilled by inference. Reject UNKNOWN
        // for new routed attempts without changing the existing identity checks.
        DB::statement(<<<'SQL'
ALTER TABLE communication_notification_delivery_attempts
ADD CONSTRAINT comm_notification_route_versions_required CHECK ((
    (route_reference IS NULL AND route_version IS NULL AND connection_reference IS NULL
        AND connection_version IS NULL AND credential_generation IS NULL)
    OR
    (route_reference IS NOT NULL AND route_version > 0 AND connection_reference IS NOT NULL
        AND connection_version > 0 AND credential_generation >= 0)
) IS TRUE) NOT VALID
SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE communication_notification_delivery_attempts DROP CONSTRAINT comm_notification_route_versions_required');
    }
};
