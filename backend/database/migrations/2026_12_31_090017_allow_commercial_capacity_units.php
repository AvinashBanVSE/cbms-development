<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX capacity_active_subject');
    }

    public function down(): void
    {
        $duplicates = DB::table('capacity_allocations')->select('pool_key', 'subject_key')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])
            ->groupBy('pool_key', 'subject_key')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new RuntimeException('Commercial capacity units must be reconciled before restoring single-allocation uniqueness.');
        }

        DB::statement("CREATE UNIQUE INDEX capacity_active_subject ON capacity_allocations (pool_key, subject_key) WHERE state IN ('reserved', 'consumed', 'uncertain')");
    }
};
