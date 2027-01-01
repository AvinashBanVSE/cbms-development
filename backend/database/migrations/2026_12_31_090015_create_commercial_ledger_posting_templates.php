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
        Schema::create('commercial_ledger_posting_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('context_reference', 150);
            $table->string('template_reference', 150);
            $table->unsignedInteger('version');
            $table->string('source_event', 100);
            $table->string('currency_code', 3);
            $table->string('debit_line_reference', 150);
            $table->string('debit_account_reference', 150);
            $table->string('credit_line_reference', 150);
            $table->string('credit_account_reference', 150);
            $table->timestampTz('effective_from', 6);
            $table->timestampTz('effective_until', 6)->nullable();
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('created_at', 6);
            $table->unique(['context_reference', 'template_reference', 'version'],
                'commercial_ledger_posting_template_version_identity');
            $table->index(['context_reference', 'source_event', 'effective_from'],
                'commercial_ledger_posting_template_lookup');
            $table->foreign(['context_reference', 'debit_account_reference'],
                'commercial_ledger_posting_template_debit_account_context')
                ->references(['context_reference', 'stable_reference'])
                ->on('commercial_ledger_accounts')->restrictOnDelete();
            $table->foreign(['context_reference', 'credit_account_reference'],
                'commercial_ledger_posting_template_credit_account_context')
                ->references(['context_reference', 'stable_reference'])
                ->on('commercial_ledger_accounts')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE commercial_ledger_posting_templates ADD CONSTRAINT commercial_ledger_posting_template_shape CHECK (
    version > 0 AND source_event = 'commercial.payment_allocated' AND currency_code = 'INR'
    AND debit_line_reference <> credit_line_reference
    AND debit_account_reference <> credit_account_reference
    AND (effective_until IS NULL OR effective_until > effective_from)
    AND length(btrim(context_reference)) > 0 AND length(btrim(template_reference)) > 0
    AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
);
CREATE FUNCTION cbms_commercial_ledger_posting_template_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Commercial ledger posting template versions are immutable';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER commercial_ledger_posting_template_immutable
    BEFORE UPDATE OR DELETE ON commercial_ledger_posting_templates
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_ledger_posting_template_guard();
CREATE TRIGGER commercial_ledger_posting_template_no_truncate
    BEFORE TRUNCATE ON commercial_ledger_posting_templates
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_ledger_posting_template_guard();
ALTER TABLE commercial_ledger_posting_templates ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_ledger_posting_template_no_truncate ON commercial_ledger_posting_templates;
DROP TRIGGER IF EXISTS commercial_ledger_posting_template_immutable ON commercial_ledger_posting_templates;
DROP FUNCTION IF EXISTS cbms_commercial_ledger_posting_template_guard();
SQL);
        Schema::dropIfExists('commercial_ledger_posting_templates');
    }
};
