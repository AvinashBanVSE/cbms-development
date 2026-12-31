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
        Schema::table('commercial_purchased_addons', function (Blueprint $table): void {
            $table->string('idempotency_key', 150)->nullable();
        });

        DB::unprepared(<<<'SQL'
UPDATE commercial_purchased_addons
SET idempotency_key = id::text
WHERE idempotency_key IS NULL;
ALTER TABLE commercial_purchased_addons ALTER COLUMN idempotency_key SET NOT NULL;
ALTER TABLE commercial_purchased_addons ADD CONSTRAINT commercial_purchased_addon_idempotency_key_shape CHECK (
    idempotency_key ~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$'
);
CREATE UNIQUE INDEX commercial_purchased_addon_idempotency_scope_unique
    ON commercial_purchased_addons (subject_reference, commercial_account_reference, idempotency_key);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS commercial_purchased_addon_idempotency_scope_unique;
ALTER TABLE commercial_purchased_addons
    DROP CONSTRAINT IF EXISTS commercial_purchased_addon_idempotency_key_shape;
SQL);

        Schema::table('commercial_purchased_addons', function (Blueprint $table): void {
            $table->dropColumn('idempotency_key');
        });
    }
};
