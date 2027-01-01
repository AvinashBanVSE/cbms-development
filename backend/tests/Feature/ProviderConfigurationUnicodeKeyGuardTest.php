<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ProviderConfigurationUnicodeKeyGuardTest extends TestCase
{
    public function test_database_guard_rejects_unicode_keys_that_can_mask_secret_names(): void
    {
        foreach ([
            ['pаsswordHash' => 'must not persist'], // Cyrillic small a
            ['nested' => [['tоkenValue' => 'must not persist']]], // Cyrillic small o
        ] as $details) {
            self::assertTrue((bool) DB::scalar(
                'SELECT cbms_provider_configuration_contains_protected_key(?::jsonb)',
                [json_encode($details, JSON_THROW_ON_ERROR)],
            ));
        }
    }

    public function test_database_guard_keeps_exact_typed_credential_references_available(): void
    {
        self::assertFalse((bool) DB::scalar(
            'SELECT cbms_provider_configuration_contains_protected_key(?::jsonb)',
            [json_encode([
                'credential_reference' => 'vault:email:one',
                'credential_generation' => 1,
            ], JSON_THROW_ON_ERROR)],
        ));
    }
}
