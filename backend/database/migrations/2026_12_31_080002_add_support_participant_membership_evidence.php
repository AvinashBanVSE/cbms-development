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
        Schema::table('support_ticket_participants', function (Blueprint $table): void {
            $table->string('membership_evidence_reference', 150)->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE support_ticket_participants
    ADD CONSTRAINT support_ticket_participant_membership_evidence_shape CHECK (
        membership_evidence_reference IS NULL OR
        (length(btrim(membership_evidence_reference)) > 0 AND membership_evidence_reference !~ '[[:cntrl:]]')
    );
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE support_ticket_participants DROP CONSTRAINT IF EXISTS support_ticket_participant_membership_evidence_shape');
        Schema::table('support_ticket_participants', function (Blueprint $table): void {
            $table->dropColumn('membership_evidence_reference');
        });
    }
};
