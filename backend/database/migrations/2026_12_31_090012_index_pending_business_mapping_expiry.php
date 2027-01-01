<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX e08d_business_mapping_expiry_batch ON business_mappings (state, expires_at, id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS e08d_business_mapping_expiry_batch');
    }
};
