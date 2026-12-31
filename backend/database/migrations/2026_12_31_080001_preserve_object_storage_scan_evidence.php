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
        Schema::table('object_storage_versions', function (Blueprint $table): void {
            $table->string('scan_evidence_reference', 150)->nullable();
        });

        DB::statement(<<<'SQL'
ALTER TABLE object_storage_versions ADD CONSTRAINT object_storage_scan_evidence_reference_shape CHECK (
    scan_evidence_reference IS NULL OR scan_evidence_reference ~ '^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$'
)
SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE object_storage_versions DROP CONSTRAINT IF EXISTS object_storage_scan_evidence_reference_shape');
        Schema::table('object_storage_versions', function (Blueprint $table): void {
            $table->dropColumn('scan_evidence_reference');
        });
    }
};
