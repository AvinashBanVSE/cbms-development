<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function ($table): void {
            $table->string('impact', 10)->nullable();
            $table->string('urgency', 10)->nullable();
            $table->string('priority', 2)->default('p3');
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE support_tickets ADD CONSTRAINT support_ticket_triage_shape CHECK (
    (impact IS NULL OR impact IN ('high','medium','low')) AND
    (urgency IS NULL OR urgency IN ('high','medium','low')) AND
    priority IN ('p1','p2','p3','p4')
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_ticket_triage_shape');
        Schema::table('support_tickets', function ($table): void {
            $table->dropColumn(['impact', 'urgency', 'priority']);
        });
    }
};
