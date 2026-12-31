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
            $table->string('actual_file_name', 255)->nullable();
            $table->string('actual_media_type', 255)->nullable();
        });
        DB::statement(<<<'SQL'
ALTER TABLE object_storage_versions ADD CONSTRAINT object_storage_scan_observations_shape CHECK (
    (actual_file_name IS NULL OR (
        length(actual_file_name) > 0 AND btrim(actual_file_name) = actual_file_name AND
        actual_file_name NOT IN ('.', '..') AND actual_file_name !~ '[[:cntrl:]/]' AND
        position(chr(92) in actual_file_name) = 0
    )) AND
    (actual_media_type IS NULL OR (
        length(actual_media_type) > 0 AND btrim(actual_media_type) = actual_media_type AND
        actual_media_type !~ '[[:cntrl:]]'
    ))
)
SQL);
    }

    public function down(): void
    {
        if (DB::table('object_storage_versions')->whereNotNull('actual_file_name')->exists()
            || DB::table('object_storage_versions')->whereNotNull('actual_media_type')->exists()) {
            throw new RuntimeException('Persisted scan observations prevent rollback.');
        }
        DB::statement('ALTER TABLE object_storage_versions DROP CONSTRAINT IF EXISTS object_storage_scan_observations_shape');
        Schema::table('object_storage_versions', function ($table): void {
            $table->dropColumn(['actual_file_name', 'actual_media_type']);
        });
    }
};
