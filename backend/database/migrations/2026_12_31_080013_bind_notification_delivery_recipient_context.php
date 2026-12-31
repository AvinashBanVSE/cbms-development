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
            $table->string('recipient_context_kind', 100)->nullable();
            $table->string('recipient_context_reference', 150)->nullable();
        });
        Schema::table('communication_notification_digest_collections', function (Blueprint $table): void {
            $table->string('recipient_eligibility_evidence_reference', 150)->nullable();
            $table->string('recipient_context_kind', 100)->nullable();
            $table->string('recipient_context_reference', 150)->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_deliveries ADD CONSTRAINT notification_delivery_recipient_context_shape CHECK (
    (recipient_context_kind IS NULL) = (recipient_context_reference IS NULL) AND
    (recipient_context_kind IS NULL OR recipient_context_kind ~ '^[a-z][a-z0-9_.-]{0,99}$') AND
    (recipient_context_reference IS NULL OR recipient_context_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$')
);
ALTER TABLE communication_notification_digest_collections ADD CONSTRAINT notification_digest_recipient_context_shape CHECK (
    (recipient_eligibility_evidence_reference IS NULL OR recipient_eligibility_evidence_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$') AND
    (recipient_context_kind IS NULL) = (recipient_context_reference IS NULL) AND
    (recipient_context_kind IS NULL OR recipient_context_kind ~ '^[a-z][a-z0-9_.-]{0,99}$') AND
    (recipient_context_reference IS NULL OR recipient_context_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$')
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_deliveries DROP CONSTRAINT IF EXISTS notification_delivery_recipient_context_shape;
ALTER TABLE communication_notification_digest_collections DROP CONSTRAINT IF EXISTS notification_digest_recipient_context_shape;
SQL);
        Schema::table('communication_notification_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['recipient_context_kind', 'recipient_context_reference']);
        });
        Schema::table('communication_notification_digest_collections', function (Blueprint $table): void {
            $table->dropColumn([
                'recipient_eligibility_evidence_reference', 'recipient_context_kind', 'recipient_context_reference',
            ]);
        });
    }
};
