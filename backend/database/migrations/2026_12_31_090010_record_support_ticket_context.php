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
            $table->string('support_context_kind', 30)->default('customer');
        });

        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_ticket_context_kind CHECK (support_context_kind IN ('customer','provider','platform_internal'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_ticket_context_kind');
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropColumn('support_context_kind');
        });
    }
};
