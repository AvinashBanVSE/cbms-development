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
        Schema::table('communication_notification_digest_items', function (Blueprint $table): void {
            $table->string('authorization_evidence_reference', 150)->nullable();
            $table->string('classification_evidence_reference', 150)->nullable();
            $table->string('recipient_eligibility_evidence_reference', 150)->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_digest_items ADD CONSTRAINT notification_digest_item_admission_shape CHECK (
    (authorization_evidence_reference IS NULL AND classification_evidence_reference IS NULL AND recipient_eligibility_evidence_reference IS NULL)
    OR (authorization_evidence_reference IS NOT NULL
     AND classification_evidence_reference IS NOT NULL
     AND recipient_eligibility_evidence_reference IS NOT NULL
     AND authorization_evidence_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$'
     AND classification_evidence_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$'
     AND recipient_eligibility_evidence_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$')
);
CREATE FUNCTION cbms_notification_digest_item_admission_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.authorization_evidence_reference IS NULL
        OR NEW.classification_evidence_reference IS NULL
        OR NEW.recipient_eligibility_evidence_reference IS NULL THEN
        RAISE EXCEPTION 'Notification digest item admission evidence is required';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_notification_digest_item_admission BEFORE INSERT ON communication_notification_digest_items
    FOR EACH ROW EXECUTE FUNCTION cbms_notification_digest_item_admission_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_digest_items DROP CONSTRAINT IF EXISTS notification_digest_item_admission_shape;
DROP TRIGGER IF EXISTS communication_notification_digest_item_admission ON communication_notification_digest_items;
DROP FUNCTION IF EXISTS cbms_notification_digest_item_admission_guard();
SQL);
        Schema::table('communication_notification_digest_items', function (Blueprint $table): void {
            $table->dropColumn([
                'authorization_evidence_reference',
                'classification_evidence_reference',
                'recipient_eligibility_evidence_reference',
            ]);
        });
    }
};
