<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialAddonType;
use App\Application\Commercial\CommercialPurchasedAddonDefinition;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialPurchasedAddonDefinitionTest extends TestCase
{
    public function test_addon_terms_preserve_quantity_and_nested_json_values(): void
    {
        $definition = $this->definition([
            'quantity' => 2,
            'service_terms' => ['features' => ['archive', 'priority'], 'accepted' => true],
        ]);

        self::assertSame(2, $definition->quantity());
        self::assertSame(64, strlen($definition->termsFingerprint()));
    }

    public function test_addon_terms_reject_mutable_non_json_nonfinite_and_sensitive_values(): void
    {
        foreach ([
            ['quantity' => 1, 'credential' => 'must-not-be-stored'],
            ['quantity' => 1, 'provider' => new DateTimeImmutable],
            ['quantity' => 1, 'provider' => fopen('php://memory', 'r+')],
            ['quantity' => 1, 'limit' => INF],
            ['quantity' => 1, 'limit' => NAN],
        ] as $terms) {
            $resource = $terms['provider'] ?? null;
            try {
                $this->definition($terms);
                self::fail('Unsafe purchased Add-on terms were accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            } finally {
                if (is_resource($resource)) {
                    fclose($resource);
                }
            }
        }
    }

    /** @param array<array-key,mixed> $terms */
    private function definition(array $terms): CommercialPurchasedAddonDefinition
    {
        return new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature,
            'organization:test',
            'commercial-account:test',
            'addon.archive',
            1,
            'addon-purchase:test',
            CanonicalIdentifier::generate(),
            null,
            $terms,
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
            new DateTimeImmutable('2031-01-01T00:00:00Z'),
        );
    }
}
