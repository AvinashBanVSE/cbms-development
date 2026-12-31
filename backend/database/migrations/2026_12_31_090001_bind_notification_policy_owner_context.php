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
        Schema::table('communication_notification_policies', function (Blueprint $table): void {
            $table->string('owner_kind', 20)->nullable();
            $table->uuid('owner_reference')->nullable();
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_policies ADD CONSTRAINT communication_notification_policy_owner_pair CHECK (
    (owner_kind IS NULL AND owner_reference IS NULL) OR
    (owner_kind IN ('main', 'provider', 'organization', 'distributor', 'shop') AND owner_reference IS NOT NULL)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE communication_notification_policies DROP CONSTRAINT IF EXISTS communication_notification_policy_owner_pair');
        Schema::table('communication_notification_policies', function (Blueprint $table): void {
            $table->dropColumn(['owner_kind', 'owner_reference']);
        });
    }
};
