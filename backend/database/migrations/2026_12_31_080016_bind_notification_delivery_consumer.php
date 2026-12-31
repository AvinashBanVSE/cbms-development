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
            $table->string('recipient_consumer_reference', 100)->nullable();
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_deliveries ADD CONSTRAINT notification_delivery_recipient_consumer_shape CHECK (
    recipient_consumer_reference IS NULL OR recipient_consumer_reference ~ '^[a-z][a-z0-9_.-]{0,99}$'
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_deliveries DROP CONSTRAINT IF EXISTS notification_delivery_recipient_consumer_shape;
SQL);
        Schema::table('communication_notification_deliveries', function (Blueprint $table): void {
            $table->dropColumn('recipient_consumer_reference');
        });
    }
};
