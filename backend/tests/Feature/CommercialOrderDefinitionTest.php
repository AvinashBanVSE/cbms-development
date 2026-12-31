<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialOrderDefinition;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialOrderDefinitionTest extends TestCase
{
    public function test_order_terms_are_named_secret_free_canonical_json(): void
    {
        $definition = $this->definition([
            'change_type' => 'upgrade',
            'accepted_terms' => ['quantity' => 2, 'included' => ['core', 'audit']],
            'source_revision' => 3,
        ]);

        self::assertSame(64, strlen($definition->termsFingerprint));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $definition->termsFingerprint);
    }

    public function test_order_terms_reject_mutable_non_json_nonfinite_and_sensitive_values(): void
    {
        foreach ([
            ['terms' => ['token' => 'do-not-store']],
            ['terms' => ['provider' => new DateTimeImmutable]],
            ['terms' => ['provider' => fopen('php://memory', 'r+')]],
            ['terms' => ['amount' => INF]],
            ['terms' => ['amount' => NAN]],
            ['topLevelList' => ['upgrade', 'accepted']],
        ] as $case) {
            $resource = $case['terms']['provider'] ?? null;
            try {
                if (array_key_exists('topLevelList', $case)) {
                    $this->definition($case['topLevelList']);
                } else {
                    $this->definition($case['terms']);
                }
                self::fail('Unsafe commercial Order terms were accepted.');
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
    private function definition(array $terms): CommercialOrderDefinition
    {
        return new CommercialOrderDefinition(
            'main-portal',
            'commercial-account:one',
            'organization:one',
            'subscription.upgrade',
            $terms,
            null,
            null,
            'order:one',
        );
    }
}
