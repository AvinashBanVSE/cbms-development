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
            $table->timestampTz('next_retry_at', 6)->nullable();
            $table->index(['state', 'next_retry_at'], 'comm_notification_delivery_retry_due_idx');
        });

        DB::statement("ALTER TABLE communication_notification_deliveries ADD CONSTRAINT comm_notification_delivery_retry_schedule_shape CHECK (next_retry_at IS NULL OR (state = 'pending' AND (valid_until IS NULL OR next_retry_at < valid_until)))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE communication_notification_deliveries DROP CONSTRAINT IF EXISTS comm_notification_delivery_retry_schedule_shape');
        Schema::table('communication_notification_deliveries', function (Blueprint $table): void {
            $table->dropIndex('comm_notification_delivery_retry_due_idx');
            $table->dropColumn('next_retry_at');
        });
    }
};
