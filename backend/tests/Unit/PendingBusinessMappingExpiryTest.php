<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\BusinessRelationships\PendingBusinessMappingExpiry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PendingBusinessMappingExpiryTest extends TestCase
{
    public function test_expiry_rejects_empty_or_unbounded_batches_before_database_access(): void
    {
        $expiry = new PendingBusinessMappingExpiry;

        try {
            $expiry->expireDue(0);
            self::fail('An empty expiry batch was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Mapping expiry batch size is unavailable.', $exception->getMessage());
        }

        try {
            $expiry->expireDue(251);
            self::fail('An unbounded expiry batch was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Mapping expiry batch size is unavailable.', $exception->getMessage());
        }
    }
}
