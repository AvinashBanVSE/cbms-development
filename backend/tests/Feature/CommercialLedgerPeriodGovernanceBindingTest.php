<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialLedgerPeriodGovernanceBinding;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use Tests\TestCase;

final class CommercialLedgerPeriodGovernanceBindingTest extends TestCase
{
    public function test_rejects_control_characters_and_malformed_utf8_in_audit_reason(): void
    {
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $this->binding($reason);
                self::fail('An invalid financial period audit reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial financial period governance binding is unavailable.',
                    $exception->getMessage());
            }
        }
    }

    private function binding(string $reason): CommercialLedgerPeriodGovernanceBinding
    {
        return new CommercialLedgerPeriodGovernanceBinding(
            'reopen', CanonicalIdentifier::generate(), 'commercial-account:ledger', 'period:2028', 'closed',
            new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2029-01-01T00:00:00Z'),
            CanonicalIdentifier::generate(), $reason,
        );
    }
}
