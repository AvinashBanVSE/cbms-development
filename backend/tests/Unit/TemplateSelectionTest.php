<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Authorization\TemplateSelection;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TemplateSelectionTest extends TestCase
{
    public function test_template_selection_requires_a_positive_version(): void
    {
        foreach ([0, -1] as $version) {
            try {
                new TemplateSelection(CanonicalIdentifier::generate(), $version);
                self::fail('Invalid template selection version was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid template selection version.', $exception->getMessage());
            }
        }

        self::assertSame(1, (new TemplateSelection(CanonicalIdentifier::generate(), 1))->version);
    }
}
