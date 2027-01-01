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
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->unsignedBigInteger('provider_relationship_version')->nullable();
        });
        DB::statement('ALTER TABLE support_tickets ADD CONSTRAINT support_ticket_provider_relationship_version CHECK (provider_relationship_version IS NULL OR provider_relationship_version > 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_ticket_provider_relationship_version');
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropColumn('provider_relationship_version');
        });
    }
};
