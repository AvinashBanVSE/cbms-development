<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalRequestInput;
use App\Application\Approval\ApprovalResolutionContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ApprovalRequestInputTest extends TestCase
{
    public function test_creator_reference_rejects_empty_overlong_control_and_malformed_utf8_values(): void
    {
        foreach ([" \t ", str_repeat('a', 151), "operator\nspoofed", "operator\xFFreference"] as $creator) {
            try {
                $this->input($creator);
                self::fail('Unsafe approval creator reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid approval request input.', $exception->getMessage());
            }
        }
    }

    public function test_creator_reference_accepts_a_bounded_unicode_identity(): void
    {
        $input = $this->input('opérateur-1');

        self::assertSame('opérateur-1', $input->creatorReference);
    }

    private function input(string $creator): ApprovalRequestInput
    {
        $now = CarbonImmutable::now();

        return new ApprovalRequestInput(
            hash('sha256', 'approval-input'),
            ApprovalResolutionContext::fromVerifiedFacts('actor-1', 'account-1', 'business-1', 'operation-1', 'target-1'),
            [],
            $now,
            $now->addHour(),
            $creator,
        );
    }
}
