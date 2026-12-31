<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Configuration\ReferenceData\ReferenceDataActivationDataElements;
use App\Shared\DataGovernance\DataElementRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ReferenceDataActivationDataElementsTest extends TestCase
{
    public function test_activation_records_have_explicit_stable_classifications(): void
    {
        $registry = new DataElementRegistry;
        ReferenceDataActivationDataElements::register($registry);

        self::assertSame('normal', $registry->get('platform_reference_data_import_batches', 'batch_snapshot')->baseline);
        self::assertSame('sensitive', $registry->get('platform_reference_data_import_batches', 'source_reference')->baseline);
        self::assertSame(['normal'], $registry->resourceBoundary('platform_reference_data_activations'));
        self::assertSame('sensitive', $registry->get('platform_reference_data_activations', 'actor_reference')->baseline);
        self::assertSame('sensitive', $registry->get('platform_reference_data_activations', 'reason')->baseline);
        self::assertSame('normal', $registry->get('platform_reference_data_activations', 'batch_reference')->baseline);
        self::assertSame('sensitive', $registry->get('platform_reference_data_active_versions', 'activation_reference')->baseline);
        self::assertSame('foundation.platform-reference-data-activations.actor-reference',
            $registry->get('platform_reference_data_activations', 'actor_reference')->identity);
    }

    public function test_activation_data_classifications_cannot_be_registered_twice(): void
    {
        $registry = new DataElementRegistry;
        ReferenceDataActivationDataElements::register($registry);

        $this->expectException(InvalidArgumentException::class);
        ReferenceDataActivationDataElements::register($registry);
    }
}
