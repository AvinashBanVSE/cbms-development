<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\AuthenticatedProviderCallbackEvidence;
use App\Application\Communication\NotificationDeliveryEvidenceType;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AuthenticatedProviderCallbackEvidenceTest extends TestCase
{
    public function test_future_dated_provider_callback_evidence_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Authenticated provider callback time is unavailable.');

        new AuthenticatedProviderCallbackEvidence(
            'provider.fixture', 1, 'provider-event.fixture', 'attempt.fixture', str_repeat('a', 64),
            NotificationDeliveryEvidenceType::ConfirmedDelivered, 'provider-message.fixture',
            CarbonImmutable::now('UTC')->addSecond(),
        );
    }
}
