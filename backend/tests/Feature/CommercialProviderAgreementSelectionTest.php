<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialPolicyModel;
use App\Application\Commercial\CommercialProviderAgreementDefinition;
use App\Application\Commercial\CommercialProviderAgreementSelection;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialProviderAgreementSelectionTest extends TestCase
{
    public function test_selection_preserves_exact_agreement_version_and_effective_window(): void
    {
        $definition = $this->definition();
        $selection = new CommercialProviderAgreementSelection(
            'agreement.main', 2, $definition, $definition->effectiveFrom, $definition->effectiveUntil,
        );

        self::assertSame(2, $selection->agreementVersion);
        self::assertSame($definition, $selection->definition);
    }

    public function test_selection_rejects_invalid_identity_version_and_date_mismatch(): void
    {
        $definition = $this->definition();
        $otherEnd = new DateTimeImmutable('2031-01-01T00:00:00Z');
        $invalid = [
            ['agreementReference' => 'Agreement with spaces'],
            ['agreementVersion' => 0],
            ['effectiveFrom' => new DateTimeImmutable('2030-01-02T00:00:00Z')],
            ['effectiveUntil' => $otherEnd],
            ['effectiveUntil' => null],
        ];

        foreach ($invalid as $overrides) {
            try {
                new CommercialProviderAgreementSelection(
                    $overrides['agreementReference'] ?? 'agreement.main',
                    $overrides['agreementVersion'] ?? 2,
                    $definition,
                    $overrides['effectiveFrom'] ?? $definition->effectiveFrom,
                    array_key_exists('effectiveUntil', $overrides)
                        ? $overrides['effectiveUntil'] : $definition->effectiveUntil,
                );
                self::fail('A mismatched Provider Agreement selection was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function definition(): CommercialProviderAgreementDefinition
    {
        return new CommercialProviderAgreementDefinition(
            'main.portal',
            CommercialPolicyModel::DirectSales,
            ['product.customer'],
            ['term.monthly'],
            'seller.main',
            'issuer.main',
            'collector.main',
            'beneficiary.main',
            'INR',
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
            new DateTimeImmutable('2032-01-01T00:00:00Z'),
        );
    }
}
