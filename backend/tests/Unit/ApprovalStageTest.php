<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Approval\ApprovalStage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ApprovalStageTest extends TestCase
{
    public function test_reviewer_selectors_must_be_a_list_with_string_kind_and_reference(): void
    {
        foreach ([
            ['user'],
            [['kind' => 'user']],
            [['kind' => 'user', 'reference' => 17]],
            [['kind' => 'user', 'reference' => str_repeat('r', 151)]],
            [['kind' => 'user', 'reference' => "reviewer\nspoofed"]],
            [['kind' => 'user', 'reference' => 'reviewer-1', 'elevated' => true]],
            ['named' => ['kind' => 'user', 'reference' => 'reviewer-1']],
        ] as $selectors) {
            try {
                $this->stage($selectors);
                self::fail('Malformed reviewer selector list was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertContains($exception->getMessage(), [
                    'Invalid approval stage.',
                    'Invalid reviewer selector.',
                ]);
            }
        }
    }

    public function test_valid_reviewer_selector_list_is_preserved(): void
    {
        $selectors = [['kind' => 'role', 'reference' => 'approver-role']];

        self::assertSame($selectors, $this->stage($selectors)->reviewerSelectors);
    }

    public function test_stage_key_fits_persistence_limit_and_rejects_unsafe_bytes(): void
    {
        foreach ([str_repeat('k', 101), "review\tstage", "review\xFF", '   '] as $key) {
            try {
                new ApprovalStage($key, 0, 1, []);
                self::fail('Invalid approval stage key was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid approval stage.', $exception->getMessage());
            }
        }

        self::assertSame('révision', (new ApprovalStage('révision', 0, 1, []))->key);
    }

    /** @param array<array-key, mixed> $selectors */
    private function stage(array $selectors): ApprovalStage
    {
        return new ApprovalStage('review', 0, 1, $selectors);
    }
}
