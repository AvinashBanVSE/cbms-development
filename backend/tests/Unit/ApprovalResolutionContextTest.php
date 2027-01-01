<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalResolutionContext;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ApprovalResolutionContextTest extends TestCase
{
    public function test_verified_context_rejects_malformed_required_and_optional_references(): void
    {
        foreach ([
            ['actorReference' => "actor\xFF"],
            ['operation' => "operation\nspoofed"],
            ['governingEntity' => "entity\x01spoofed"],
            ['roleReferences' => [17]],
            ['roleReferences' => ['']],
            ['roleReferences' => ["role\xFF"]],
            ['beneficiaryReferences' => [null]],
            ['beneficiaryReferences' => ["account\x7Freference"]],
        ] as $override) {
            try {
                $this->context($override);
                self::fail('Malformed verified approval context was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid verified approval context.', $exception->getMessage());
            }
        }
    }

    public function test_verified_context_preserves_valid_reference_lists_and_deduplicates_them(): void
    {
        $context = $this->context(['roleReferences' => ['role-1', 'role-1'], 'beneficiaryReferences' => ['account-1']]);

        self::assertSame(['role-1'], $context->roleReferences);
        self::assertSame(['account-1'], $context->beneficiaryReferences);
    }

    /** @param array<string,mixed> $override */
    private function context(array $override = []): ApprovalResolutionContext
    {
        return ApprovalResolutionContext::fromVerifiedFacts(
            $override['actorReference'] ?? 'actor-1',
            'account-1',
            'business-1',
            $override['operation'] ?? 'roles.revise',
            'target-1',
            $override['roleReferences'] ?? [],
            $override['beneficiaryReferences'] ?? [],
            governingEntity: $override['governingEntity'] ?? '',
        );
    }
}
