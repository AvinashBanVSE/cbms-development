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
        Schema::table('communication_notification_deliveries', function (Blueprint $table): void {
            $table->string('recipient_eligibility_evidence_reference', 150)->nullable();
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_deliveries ADD CONSTRAINT notification_delivery_eligibility_evidence_shape CHECK (
    recipient_eligibility_evidence_reference IS NULL OR
    recipient_eligibility_evidence_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$'
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE communication_notification_deliveries DROP CONSTRAINT IF EXISTS notification_delivery_eligibility_evidence_shape');
        Schema::table('communication_notification_deliveries', function (Blueprint $table): void {
            $table->dropColumn('recipient_eligibility_evidence_reference');
        });
    }
};
