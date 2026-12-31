<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_commercial_settlement_obligation_immutable_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial settlement obligations are immutable';
END $$;

CREATE TRIGGER commercial_settlement_obligation_immutable
    BEFORE UPDATE OR DELETE ON commercial_settlement_obligations
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_settlement_obligation_immutable_guard();
CREATE TRIGGER commercial_settlement_obligation_no_truncate
    BEFORE TRUNCATE ON commercial_settlement_obligations
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_settlement_obligation_immutable_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_settlement_obligation_no_truncate ON commercial_settlement_obligations;
DROP TRIGGER IF EXISTS commercial_settlement_obligation_immutable ON commercial_settlement_obligations;
DROP FUNCTION IF EXISTS cbms_commercial_settlement_obligation_immutable_guard();
SQL);
    }
};
