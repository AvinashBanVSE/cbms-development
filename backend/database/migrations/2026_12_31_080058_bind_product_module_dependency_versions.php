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
        Schema::create('commercial_product_module_closure_bindings', function (Blueprint $table): void {
            $table->uuid('product_version_id');
            $table->string('module_reference', 100);
            $table->unsignedBigInteger('module_version');
            $table->timestampTz('created_at', 6);
            $table->primary(['product_version_id', 'module_reference'], 'commercial_product_module_closure_identity');
            $table->foreign('product_version_id')->references('id')->on('commercial_catalogue_versions')
                ->restrictOnDelete();
            $table->index(['module_reference', 'module_version'], 'commercial_product_module_closure_module_version');
        });

        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_commercial_product_module_closure_guard() RETURNS trigger LANGUAGE plpgsql AS $$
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
           AND module_type = 'module' AND module_state = 'published' THEN
            RETURN NEW;
        END IF;
    END IF;

    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Commercial Product Module dependency binding is immutable and must reference exact Published versions';
END $$;

CREATE TRIGGER commercial_product_module_closure_guard
    BEFORE INSERT OR UPDATE OR DELETE ON commercial_product_module_closure_bindings
    FOR EACH ROW EXECUTE FUNCTION cbms_commercial_product_module_closure_guard();
CREATE TRIGGER commercial_product_module_closure_no_truncate
    BEFORE TRUNCATE ON commercial_product_module_closure_bindings
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_commercial_product_module_closure_guard();
ALTER TABLE commercial_product_module_closure_bindings ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS commercial_product_module_closure_no_truncate ON commercial_product_module_closure_bindings;
DROP TRIGGER IF EXISTS commercial_product_module_closure_guard ON commercial_product_module_closure_bindings;
DROP FUNCTION IF EXISTS cbms_commercial_product_module_closure_guard();
SQL);
        Schema::dropIfExists('commercial_product_module_closure_bindings');
    }
};
