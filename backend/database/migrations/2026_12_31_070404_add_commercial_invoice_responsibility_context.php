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
        Schema::table('commercial_invoices', function (Blueprint $table): void {
            $table->string('seller_reference', 150)->nullable();
            $table->string('issuer_reference', 150)->nullable();
            $table->string('billing_party_reference', 150)->nullable();
            $table->string('tax_context_reference', 150)->nullable();
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_invoices ADD CONSTRAINT commercial_invoice_responsibility_shape CHECK (
    (seller_reference IS NULL OR length(btrim(seller_reference)) > 0) AND
    (issuer_reference IS NULL OR length(btrim(issuer_reference)) > 0) AND
    (billing_party_reference IS NULL OR length(btrim(billing_party_reference)) > 0) AND
    (tax_context_reference IS NULL OR length(btrim(tax_context_reference)) > 0)
);
SQL);
    }

    public function down(): void
    {
        if (DB::table('commercial_invoices')->whereNotNull('seller_reference')
            ->orWhereNotNull('issuer_reference')->orWhereNotNull('billing_party_reference')
            ->orWhereNotNull('tax_context_reference')->exists()) {
            throw new RuntimeException('Commercial invoice responsibility evidence must be preserved.');
        }
        DB::unprepared('ALTER TABLE commercial_invoices DROP CONSTRAINT commercial_invoice_responsibility_shape');
        Schema::table('commercial_invoices', function (Blueprint $table): void {
            $table->dropColumn(['seller_reference', 'issuer_reference', 'billing_party_reference', 'tax_context_reference']);
        });
    }
};
