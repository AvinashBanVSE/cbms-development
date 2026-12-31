<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE support_ticket_participants ADD CONSTRAINT support_ticket_participant_role_registered CHECK (participant_role IN ('customer', 'provider_agent'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE support_ticket_participants DROP CONSTRAINT IF EXISTS support_ticket_participant_role_registered');
    }
};
