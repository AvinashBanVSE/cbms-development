<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function ($table): void {
            $table->timestampTz('triaged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function ($table): void {
            $table->dropColumn('triaged_at');
        });
    }
};
