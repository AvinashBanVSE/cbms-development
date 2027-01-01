<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use Tests\TestCase;

final class CanonicalIdentifierContractTest extends TestCase
{
    public function test_parser_rejects_invalid_variant_and_truncated_uuidv7_values(): void
    {
        foreach ([
            '018f0f5e-7b2c-7f93-0a2d-123456789abc', // invalid variant
            '018f0f5e-7b2c-7f93-8a2d-123456789ab', // truncated
        ] as $value) {
            try {
                CanonicalIdentifier::fromString($value);
                self::fail('Noncanonical identifier was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid canonical identifier.', $exception->getMessage());
            }
        }
    }
}
