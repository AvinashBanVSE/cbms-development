<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE commercial_subscription_capacity_bindings (
    id uuid PRIMARY KEY,
    subscription_id uuid NOT NULL REFERENCES commercial_subscriptions(id) ON DELETE RESTRICT,
    product_reference varchar(100) NOT NULL,
    product_version bigint NOT NULL,
    capacity_reference varchar(100) NOT NULL,
    capacity_version bigint NOT NULL,
    kind varchar(40) NOT NULL,
    reservation_reference varchar(100) NOT NULL,
    definition_fingerprint char(64) NOT NULL,
    created_at timestamptz(6) NOT NULL,
    CONSTRAINT commercial_subscription_capacity_binding_identity
        UNIQUE (subscription_id, capacity_reference),
    CONSTRAINT commercial_subscription_capacity_binding_shape CHECK (
        product_reference ~ '^[a-z][a-z0-9_.-]{0,99}$' AND
        capacity_reference ~ '^[a-z][a-z0-9_.-]{0,99}$' AND
        reservation_reference ~ '^[a-z][a-z0-9_.-]{0,99}$' AND
        product_version > 0 AND capacity_version > 0 AND
        kind IN ('client', 'business_unit', 'domain.custom', 'branding.custom', 'storage.unified') AND
        definition_fingerprint ~ '^[0-9a-f]{64}$'
    )
);
CREATE INDEX commercial_subscription_capacity_binding_product
    ON commercial_subscription_capacity_bindings (subscription_id, product_reference, product_version);
CREATE FUNCTION cbms_commercial_subscription_capacity_binding_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Commercial subscription Capacity bindings are immutable';
END $$;
CREATE TRIGGER commercial_subscription_capacity_binding_immutable
    BEFORE UPDATE OR DELETE ON commercial_subscription_capacity_bindings
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_subscription_capacity_binding_guard();
CREATE TRIGGER commercial_subscription_capacity_binding_no_truncate
    BEFORE TRUNCATE ON commercial_subscription_capacity_bindings
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_subscription_capacity_binding_guard();
ALTER TABLE commercial_subscription_capacity_bindings ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_subscription_capacity_binding_no_truncate ON commercial_subscription_capacity_bindings;
DROP TRIGGER IF EXISTS commercial_subscription_capacity_binding_immutable ON commercial_subscription_capacity_bindings;
DROP FUNCTION IF EXISTS cbms_commercial_subscription_capacity_binding_guard();
DROP INDEX IF EXISTS commercial_subscription_capacity_binding_product;
DROP TABLE IF EXISTS commercial_subscription_capacity_bindings;
SQL);
    }
};
