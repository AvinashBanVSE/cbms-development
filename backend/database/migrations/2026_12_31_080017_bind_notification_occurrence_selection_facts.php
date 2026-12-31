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
        Schema::table('communication_event_occurrences', function (Blueprint $table): void {
            $table->string('subject_reference', 150)->nullable();
            $table->string('assignment_reference', 150)->nullable();
            $table->unsignedBigInteger('assignment_version')->nullable();
            $table->string('workflow_reference', 150)->nullable();
            $table->string('workflow_stage_reference', 150)->nullable();
            $table->unsignedBigInteger('workflow_stage_version')->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_event_occurrences ADD CONSTRAINT communication_event_occurrence_selection_facts_shape CHECK (
    (subject_reference IS NULL OR (length(btrim(subject_reference)) BETWEEN 1 AND 150 AND subject_reference !~ '[[:cntrl:]]')) AND
    ((assignment_reference IS NULL) = (assignment_version IS NULL)) AND
    (assignment_reference IS NULL OR (length(btrim(assignment_reference)) BETWEEN 1 AND 150
        AND assignment_reference !~ '[[:cntrl:]]' AND assignment_version > 0)) AND
    ((workflow_reference IS NULL) = (workflow_stage_reference IS NULL)) AND
    ((workflow_reference IS NULL) = (workflow_stage_version IS NULL)) AND
    (workflow_reference IS NULL OR (length(btrim(workflow_reference)) BETWEEN 1 AND 150
        AND workflow_reference !~ '[[:cntrl:]]' AND length(btrim(workflow_stage_reference)) BETWEEN 1 AND 150
        AND workflow_stage_reference !~ '[[:cntrl:]]' AND workflow_stage_version > 0))
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_event_occurrences DROP CONSTRAINT IF EXISTS communication_event_occurrence_selection_facts_shape;
SQL);
        Schema::table('communication_event_occurrences', function (Blueprint $table): void {
            $table->dropColumn([
                'subject_reference', 'assignment_reference', 'assignment_version',
                'workflow_reference', 'workflow_stage_reference', 'workflow_stage_version',
            ]);
        });
    }
};
