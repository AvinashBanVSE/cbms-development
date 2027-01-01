<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE commercial_product_capacity_bindings (
    product_version_id uuid NOT NULL REFERENCES commercial_catalogue_versions(id) ON DELETE RESTRICT,
    capacity_reference varchar(100) NOT NULL,
    capacity_version bigint NOT NULL,
    created_at timestamptz(6) NOT NULL,
    CONSTRAINT commercial_product_capacity_binding_identity PRIMARY KEY (product_version_id, capacity_reference),
    CONSTRAINT commercial_product_capacity_binding_shape CHECK (
        capacity_reference ~ '^[a-z][a-z0-9_.-]{0,99}$' AND capacity_version > 0
    )
);

INSERT INTO commercial_product_capacity_bindings
    (product_version_id, capacity_reference, capacity_version, created_at)
SELECT product_versions.id, capacity_refs.value, capacity_versions.version, product_publications.recorded_at
  FROM commercial_catalogue_versions AS product_versions
  JOIN commercial_catalogues AS products ON products.id = product_versions.catalogue_id
  JOIN commercial_catalogue_history AS product_publications
    ON product_publications.version_id = product_versions.id
   AND product_publications.action = 'version_published' AND product_publications.to_state = 'published'
 CROSS JOIN LATERAL jsonb_array_elements_text((product_versions.definition::jsonb)->'capacity_references') AS capacity_refs(value)
  JOIN commercial_catalogues AS capacities
    ON capacities.record_type = 'capacity' AND capacities.stable_reference = capacity_refs.value
  JOIN LATERAL (
        SELECT versions.version, capacity_publications.recorded_at
          FROM commercial_catalogue_versions AS versions
          JOIN commercial_catalogue_history AS capacity_publications
            ON capacity_publications.version_id = versions.id
           AND capacity_publications.action = 'version_published'
           AND capacity_publications.to_state = 'published'
         WHERE versions.catalogue_id = capacities.id AND versions.state = 'published'
           AND capacity_publications.recorded_at <= product_publications.recorded_at
         ORDER BY capacity_publications.recorded_at DESC, versions.version DESC
         LIMIT 1
  ) AS capacity_versions ON true
 WHERE products.record_type = 'product' AND product_versions.state = 'published';

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
          FROM commercial_catalogue_versions AS product_versions
          JOIN commercial_catalogues AS products ON products.id = product_versions.catalogue_id
          JOIN commercial_catalogue_history AS product_publications
            ON product_publications.version_id = product_versions.id
           AND product_publications.action = 'version_published' AND product_publications.to_state = 'published'
         CROSS JOIN LATERAL jsonb_array_elements_text((product_versions.definition::jsonb)->'capacity_references') AS capacity_refs(value)
          LEFT JOIN commercial_product_capacity_bindings AS bindings
            ON bindings.product_version_id = product_versions.id
           AND bindings.capacity_reference = capacity_refs.value
         WHERE products.record_type = 'product' AND product_versions.state = 'published'
           AND bindings.product_version_id IS NULL
    ) THEN
        RAISE EXCEPTION 'Published Product has an unbound commercial Capacity';
    END IF;
    IF EXISTS (
        SELECT 1 FROM commercial_catalogue_versions AS product_versions
         JOIN commercial_catalogues AS products ON products.id = product_versions.catalogue_id
         WHERE products.record_type = 'product' AND product_versions.state = 'published'
           AND NOT EXISTS (
               SELECT 1 FROM commercial_catalogue_history AS product_publications
                WHERE product_publications.version_id = product_versions.id
                  AND product_publications.action = 'version_published'
                  AND product_publications.to_state = 'published'
           )
    ) THEN
        RAISE EXCEPTION 'Published Product has no immutable publication history for Capacity binding';
    END IF;
END $$;

CREATE FUNCTION cbms_commercial_product_capacity_binding_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    product_type text;
    product_state text;
    capacity_type text;
    capacity_state text;
BEGIN
    IF TG_OP = 'INSERT' THEN
        SELECT catalogues.record_type, versions.state
          INTO product_type, product_state
          FROM commercial_catalogue_versions AS versions
          JOIN commercial_catalogues AS catalogues ON catalogues.id = versions.catalogue_id
         WHERE versions.id = NEW.product_version_id;
        SELECT catalogues.record_type, versions.state
          INTO capacity_type, capacity_state
          FROM commercial_catalogues AS catalogues
          JOIN commercial_catalogue_versions AS versions ON versions.catalogue_id = catalogues.id
         WHERE catalogues.record_type = 'capacity'
           AND catalogues.stable_reference = NEW.capacity_reference
           AND versions.version = NEW.capacity_version;
        IF product_type = 'product' AND product_state = 'published'
           AND EXISTS (
               SELECT 1 FROM commercial_catalogue_versions AS product_versions
                WHERE product_versions.id = NEW.product_version_id
                  AND (product_versions.definition::jsonb)->'capacity_references' ? NEW.capacity_reference
           )
           AND capacity_type = 'capacity' AND capacity_state = 'published' THEN
            RETURN NEW;
        END IF;
    END IF;

    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial Product Capacity binding is immutable and must reference exact Published versions';
END $$;

CREATE TRIGGER commercial_product_capacity_binding_guard
    BEFORE INSERT OR UPDATE OR DELETE ON commercial_product_capacity_bindings
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_product_capacity_binding_guard();
CREATE TRIGGER commercial_product_capacity_binding_no_truncate
    BEFORE TRUNCATE ON commercial_product_capacity_bindings
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_product_capacity_binding_guard();
ALTER TABLE commercial_product_capacity_bindings ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_product_capacity_binding_no_truncate ON commercial_product_capacity_bindings;
DROP TRIGGER IF EXISTS commercial_product_capacity_binding_guard ON commercial_product_capacity_bindings;
DROP FUNCTION IF EXISTS cbms_commercial_product_capacity_binding_guard();
DROP TABLE IF EXISTS commercial_product_capacity_bindings;
SQL);
    }
};
