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
        Schema::table('support_ticket_sla_measurements', function (Blueprint $table): void {
            $table->string('provider_agreement_reference', 150)->nullable();
            $table->unsignedBigInteger('provider_agreement_version')->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE support_ticket_sla_measurements ADD CONSTRAINT support_ticket_sla_measurement_agreement_shape CHECK (
    (provider_agreement_reference IS NULL AND provider_agreement_version IS NULL) OR
    (provider_agreement_reference IS NOT NULL AND length(btrim(provider_agreement_reference)) > 0
        AND provider_agreement_version > 0)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE support_ticket_sla_measurements DROP CONSTRAINT IF EXISTS support_ticket_sla_measurement_agreement_shape');
        Schema::table('support_ticket_sla_measurements', function (Blueprint $table): void {
            $table->dropColumn(['provider_agreement_reference', 'provider_agreement_version']);
        });
    }
};
