<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class CanonicalIdentifierContractTest extends TestCase
{
    #[Test]
    public function generated_identifiers_are_canonical_uuidv7_values_and_round_trip(): void
    {
        $identifier = CanonicalIdentifier::generate();

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
            $identifier->value,
        );
        self::assertSame($identifier->value, CanonicalIdentifier::fromString($identifier->value)->value);
    }

    #[Test]
    public function parser_rejects_noncanonical_uuid_versions_variants_and_case(): void
    {
        foreach ([
            '018f0f5e-7b2c-4f93-8a2d-123456789abc', // UUIDv4
            '018f0f5e-7b2c-7f93-0a2d-123456789abc', // invalid variant
            '018F0F5E-7B2C-7F93-8A2D-123456789ABC', // uppercase is not canonical
            '018f0f5e-7b2c-7f93-8a2d-123456789ab', // truncated
            'not-an-identifier',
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
