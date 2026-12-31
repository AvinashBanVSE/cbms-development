<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER e08d_business_mapping_lifecycle ON business_mappings;
CREATE TRIGGER e08d_business_mapping_lifecycle
    AFTER INSERT OR UPDATE OR DELETE ON business_mappings
    FOR EACH ROW EXECUTE FUNCTION cbms_e08d_mapping_transition_guard();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Mapping history must be written after its mapping identity exists.');
    }
};
