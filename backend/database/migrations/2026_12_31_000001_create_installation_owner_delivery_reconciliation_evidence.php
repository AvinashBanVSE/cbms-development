<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE installation_owner_delivery_reconciliations (
                id uuid PRIMARY KEY,
                setup_id uuid NOT NULL REFERENCES installation_owner_setups(id),
                purpose varchar(80) NOT NULL CHECK (purpose IN (
                    'installation.session','installation.temporary','installation.totp',
                    'installation.email','installation.setup'
                )),
                delivery_reference varchar(150) NOT NULL CHECK (delivery_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$'),
                outcome varchar(20) NOT NULL CHECK (outcome IN ('delivered','not_delivered','unknown')),
                evidence_reference varchar(150) NOT NULL CHECK (evidence_reference ~ '^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$'),
                reconciled_at timestamptz NOT NULL
            );
            CREATE INDEX installation_owner_delivery_reconciliation_lookup
                ON installation_owner_delivery_reconciliations(setup_id, purpose, reconciled_at DESC);
            REVOKE UPDATE, DELETE, TRUNCATE ON installation_owner_delivery_reconciliations FROM PUBLIC;
            CREATE FUNCTION reject_installation_owner_delivery_reconciliation_mutation() RETURNS trigger
            LANGUAGE plpgsql AS $$ BEGIN
                RAISE EXCEPTION 'Owner delivery reconciliation evidence is append-only';
            END $$;
            CREATE TRIGGER installation_owner_delivery_reconciliation_append_only
                BEFORE UPDATE OR DELETE ON installation_owner_delivery_reconciliations
                FOR EACH ROW EXECUTE FUNCTION reject_installation_owner_delivery_reconciliation_mutation();
            CREATE TRIGGER installation_owner_delivery_reconciliation_no_truncate
                BEFORE TRUNCATE ON installation_owner_delivery_reconciliations
                FOR EACH STATEMENT EXECUTE FUNCTION reject_installation_owner_delivery_reconciliation_mutation();
            SQL);
    }

    public function down(): void
    {
        throw new LogicException('Owner delivery reconciliation evidence requires an approved preservation procedure.');
    }
};
