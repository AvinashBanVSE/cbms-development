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
        Schema::table('platform_reference_data_import_batches', function (Blueprint $table): void {
            $table->string('actor_reference', 150)->nullable();
            $table->string('reason', 500)->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE platform_reference_data_import_batches ADD CONSTRAINT platform_reference_data_batch_actor_reason_shape CHECK (
    (actor_reference IS NULL AND reason IS NULL) OR
    (actor_reference IS NOT NULL AND length(btrim(actor_reference)) BETWEEN 1 AND 150
     AND actor_reference !~ '[[:cntrl:]]' AND reason IS NOT NULL
     AND length(btrim(reason)) BETWEEN 1 AND 500 AND reason !~ '[[:cntrl:]]')
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE platform_reference_data_import_batches DROP CONSTRAINT IF EXISTS platform_reference_data_batch_actor_reason_shape');
        Schema::table('platform_reference_data_import_batches', function (Blueprint $table): void {
            $table->dropColumn(['actor_reference', 'reason']);
        });
    }
};
