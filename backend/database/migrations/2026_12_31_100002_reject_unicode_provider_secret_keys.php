<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION cbms_provider_configuration_contains_protected_key(document jsonb) RETURNS boolean
LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE AS $$
    SELECT CASE jsonb_typeof(document)
        WHEN 'object' THEN EXISTS (
            WITH entries AS (
                SELECT entry.key AS raw_key, entry.nested_value,
                    lower(regexp_replace(entry.key, '[^a-zA-Z0-9]+', '', 'g')) AS compact_key
                FROM jsonb_each(document) AS entry(key, nested_value)
            )
            SELECT 1 FROM entries
            WHERE octet_length(raw_key) <> char_length(raw_key)
                OR (
                    raw_key NOT IN ('credential_reference', 'credential_generation')
                    AND compact_key ~ '(auth|bearer|credential|endpoint|password|secret|token|webhook|apikey|accesskey|privatekey)'
                )
                OR cbms_provider_configuration_contains_protected_key(nested_value)
        )
        WHEN 'array' THEN EXISTS (
            SELECT 1 FROM jsonb_array_elements(document) AS item(nested_value)
            WHERE cbms_provider_configuration_contains_protected_key(item.nested_value)
        )
        ELSE FALSE
    END
$$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION cbms_provider_configuration_contains_protected_key(document jsonb) RETURNS boolean
LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE AS $$
    SELECT CASE jsonb_typeof(document)
        WHEN 'object' THEN EXISTS (
            WITH entries AS (
                SELECT entry.key AS raw_key, entry.nested_value,
                    lower(regexp_replace(entry.key, '[^a-zA-Z0-9]+', '', 'g')) AS compact_key
                FROM jsonb_each(document) AS entry(key, nested_value)
            )
            SELECT 1 FROM entries
            WHERE raw_key NOT IN ('credential_reference', 'credential_generation')
                AND compact_key ~ '(auth|bearer|credential|endpoint|password|secret|token|webhook|apikey|accesskey|privatekey)'
                OR cbms_provider_configuration_contains_protected_key(nested_value)
        )
        WHEN 'array' THEN EXISTS (
            SELECT 1 FROM jsonb_array_elements(document) AS item(nested_value)
            WHERE cbms_provider_configuration_contains_protected_key(item.nested_value)
        )
        ELSE FALSE
    END
$$;
SQL);
    }
};
