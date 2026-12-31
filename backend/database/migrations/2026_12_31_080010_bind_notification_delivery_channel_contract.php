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
        Schema::table('communication_channel_catalogues', function (Blueprint $table): void {
            $table->unique(['id', 'channel'], 'comm_channel_catalogue_delivery_identity_uq');
        });
        Schema::table('communication_channel_effective_contract_history', function (Blueprint $table): void {
            $table->unique(
                ['catalogue_id', 'generation', 'contract_version_id', 'contract_revision'],
                'comm_effective_contract_delivery_binding_uq',
            );
        });
        Schema::table('communication_notification_deliveries', function (Blueprint $table): void {
            $table->uuid('channel_catalogue_id')->nullable();
            $table->uuid('channel_contract_version_id')->nullable();
            $table->unsignedBigInteger('channel_contract_revision')->nullable();
            $table->unsignedBigInteger('channel_contract_generation')->nullable();
            $table->foreign(['channel_catalogue_id', 'channel'], 'comm_delivery_channel_catalogue_fk')
                ->references(['id', 'channel'])->on('communication_channel_catalogues')->restrictOnDelete();
            $table->foreign([
                'channel_catalogue_id', 'channel_contract_generation',
                'channel_contract_version_id', 'channel_contract_revision',
            ], 'comm_delivery_channel_contract_history_fk')
                ->references(['catalogue_id', 'generation', 'contract_version_id', 'contract_revision'])
                ->on('communication_channel_effective_contract_history')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE communication_notification_deliveries ADD CONSTRAINT notification_delivery_channel_contract_binding CHECK (
    (channel_catalogue_id IS NULL AND channel_contract_version_id IS NULL AND
     channel_contract_revision IS NULL AND channel_contract_generation IS NULL) OR
    (channel_catalogue_id IS NOT NULL AND channel_contract_version_id IS NOT NULL AND
     channel_contract_revision IS NOT NULL AND channel_contract_revision > 0 AND
     channel_contract_generation IS NOT NULL AND channel_contract_generation > 0)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE communication_notification_deliveries DROP CONSTRAINT IF EXISTS notification_delivery_channel_contract_binding');
        Schema::table('communication_notification_deliveries', function (Blueprint $table): void {
            $table->dropForeign('comm_delivery_channel_contract_history_fk');
            $table->dropForeign('comm_delivery_channel_catalogue_fk');
            $table->dropColumn([
                'channel_catalogue_id', 'channel_contract_version_id',
                'channel_contract_revision', 'channel_contract_generation',
            ]);
        });
        Schema::table('communication_channel_effective_contract_history', function (Blueprint $table): void {
            $table->dropUnique('comm_effective_contract_delivery_binding_uq');
        });
        Schema::table('communication_channel_catalogues', function (Blueprint $table): void {
            $table->dropUnique('comm_channel_catalogue_delivery_identity_uq');
        });
    }
};
