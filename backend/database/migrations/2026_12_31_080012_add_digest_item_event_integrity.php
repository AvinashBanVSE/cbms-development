<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communication_notification_digest_items', function (Blueprint $table): void {
            $table->foreign('event_occurrence_id', 'comm_notification_digest_item_event_fk')
                ->references('id')->on('communication_event_occurrences')->restrictOnDelete();
            $table->unique(['collection_id', 'event_occurrence_id'], 'comm_notification_digest_item_event_uq');
        });
    }

    public function down(): void
    {
        Schema::table('communication_notification_digest_items', function (Blueprint $table): void {
            $table->dropUnique('comm_notification_digest_item_event_uq');
            $table->dropForeign('comm_notification_digest_item_event_fk');
        });
    }
};
