<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('object_storage_versions', function ($table): void {
            $table->string('scanner_reference', 150)->nullable();
            $table->string('scanner_version', 80)->nullable();
        });

        DB::statement(<<<'SQL'
ALTER TABLE object_storage_versions ADD CONSTRAINT object_storage_scanner_identity_shape CHECK (
    (scanner_reference IS NULL AND scanner_version IS NULL) OR
    (scanner_reference IS NOT NULL AND scanner_version IS NOT NULL AND
     scanner_reference ~ '^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$' AND
     scanner_version ~ '^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,79}$')
)
SQL);
    }

    public function down(): void
    {
        if (DB::table('object_storage_versions')->whereNotNull('scanner_reference')->exists()
            || DB::table('object_storage_versions')->whereNotNull('scanner_version')->exists()) {
            throw new RuntimeException('Persisted scanner identity prevents rollback.');
        }
        DB::statement('ALTER TABLE object_storage_versions DROP CONSTRAINT IF EXISTS object_storage_scanner_identity_shape');
        Schema::table('object_storage_versions', function ($table): void {
            $table->dropColumn(['scanner_reference', 'scanner_version']);
        });
    }
};
