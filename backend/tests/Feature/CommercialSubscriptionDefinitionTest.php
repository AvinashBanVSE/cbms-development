<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialSubscriptionDefinitionTest extends TestCase
{
    public function test_subscription_terms_accept_only_finite_json_values(): void
    {
        $definition = $this->definition([
            'terms_reference' => 'terms:accepted',
            'limits' => ['users' => 10, 'metered' => true, 'note' => null],
            'features' => ['alpha', 'beta'],
        ]);

        self::assertSame(
            '{"features":["alpha","beta"],"limits":{"metered":true,"note":null,"users":10},"terms_reference":"terms:accepted"}',
            $definition->canonicalTerms(),
        );

        foreach ([new DateTimeImmutable, fopen('php://memory', 'r+'), INF, NAN] as $unsupported) {
            try {
                $this->definition(['terms_reference' => 'terms:accepted', 'unsupported' => $unsupported]);
                self::fail('Non-JSON or non-finite accepted terms were retained.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial subscription terms are unavailable.', $exception->getMessage());
            } finally {
                if (is_resource($unsupported)) {
                    fclose($unsupported);
                }
            }
        }
    }

    /** @param array<array-key,mixed> $terms */
    private function definition(array $terms): CommercialSubscriptionDefinition
    {
        return new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:test',
            'commercial-account:test',
            'product.test',
            1,
            $terms,
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
            new DateTimeImmutable('2031-01-01T00:00:00Z'),
        );
    }
}
