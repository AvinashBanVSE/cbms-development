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
        Schema::create('commercial_product_module_bindings', function (Blueprint $table): void {
            $table->uuid('product_version_id');
            $table->string('module_reference', 100);
            $table->unsignedBigInteger('module_version');
            $table->timestampTz('created_at', 6);
            $table->primary(['product_version_id', 'module_reference'], 'commercial_product_module_binding_identity');
            $table->foreign('product_version_id')->references('id')->on('commercial_catalogue_versions')
                ->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
INSERT INTO commercial_product_module_bindings
    (product_version_id, module_reference, module_version, created_at)
SELECT product_versions.id, module_refs.value, module_versions.version, product_publications.recorded_at
  FROM commercial_catalogue_versions AS product_versions
  JOIN commercial_catalogues AS products ON products.id = product_versions.catalogue_id
  JOIN commercial_catalogue_history AS product_publications
    ON product_publications.version_id = product_versions.id
   AND product_publications.action = 'version_published' AND product_publications.to_state = 'published'
 CROSS JOIN LATERAL jsonb_array_elements_text((product_versions.definition::jsonb)->'module_references') AS module_refs(value)
  JOIN commercial_catalogues AS modules
    ON modules.record_type = 'module' AND modules.stable_reference = module_refs.value
  JOIN LATERAL (
        SELECT versions.version, module_publications.recorded_at
          FROM commercial_catalogue_versions AS versions
          JOIN commercial_catalogue_history AS module_publications
            ON module_publications.version_id = versions.id
           AND module_publications.action = 'version_published'
           AND module_publications.to_state = 'published'
         WHERE versions.catalogue_id = modules.id AND versions.state = 'published'
           AND module_publications.recorded_at <= product_publications.recorded_at
         ORDER BY module_publications.recorded_at DESC, versions.version DESC
         LIMIT 1
  ) AS module_versions ON true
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
         CROSS JOIN LATERAL jsonb_array_elements_text((product_versions.definition::jsonb)->'module_references') AS module_refs(value)
          LEFT JOIN commercial_product_module_bindings AS bindings
            ON bindings.product_version_id = product_versions.id
           AND bindings.module_reference = module_refs.value
         WHERE products.record_type = 'product' AND product_versions.state = 'published'
           AND bindings.product_version_id IS NULL
    ) THEN
        RAISE EXCEPTION 'Published Product has an unbound commercial Module';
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
        RAISE EXCEPTION 'Published Product has no immutable publication history for Module binding';
    END IF;
END $$;

CREATE FUNCTION cbms_commercial_product_module_binding_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    product_type text;
    product_state text;
    module_type text;
    module_state text;
BEGIN
    IF TG_OP = 'INSERT' THEN
        SELECT catalogues.record_type, versions.state
          INTO product_type, product_state
          FROM commercial_catalogue_versions AS versions
          JOIN commercial_catalogues AS catalogues ON catalogues.id = versions.catalogue_id
         WHERE versions.id = NEW.product_version_id;
        SELECT catalogues.record_type, versions.state
          INTO module_type, module_state
          FROM commercial_catalogues AS catalogues
          JOIN commercial_catalogue_versions AS versions ON versions.catalogue_id = catalogues.id
         WHERE catalogues.record_type = 'module'
           AND catalogues.stable_reference = NEW.module_reference
           AND versions.version = NEW.module_version;
        IF product_type = 'product' AND product_state = 'published'
           AND EXISTS (
               SELECT 1 FROM commercial_catalogue_versions AS product_versions
                WHERE product_versions.id = NEW.product_version_id
                  AND (product_versions.definition::jsonb)->'module_references' ? NEW.module_reference
           )
           AND module_type = 'module' AND module_state = 'published' THEN
            RETURN NEW;
        END IF;
    END IF;

    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial Product Module binding is immutable and must reference exact Published versions';
END $$;

CREATE TRIGGER commercial_product_module_binding_guard
    BEFORE INSERT OR UPDATE OR DELETE ON commercial_product_module_bindings
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_product_module_binding_guard();
CREATE TRIGGER commercial_product_module_binding_no_truncate
    BEFORE TRUNCATE ON commercial_product_module_bindings
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_product_module_binding_guard();
ALTER TABLE commercial_product_module_bindings ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_product_module_binding_no_truncate ON commercial_product_module_bindings;
DROP TRIGGER IF EXISTS commercial_product_module_binding_guard ON commercial_product_module_bindings;
DROP FUNCTION IF EXISTS cbms_commercial_product_module_binding_guard();
SQL);
        Schema::dropIfExists('commercial_product_module_bindings');
    }
};
