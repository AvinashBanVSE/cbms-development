<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\CustomerExportFileDisclosure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CustomerExportFileDisclosureTest extends TestCase
{
    public function test_valid_encrypted_file_metadata_is_disclosable_without_storage_locator(): void
    {
        $disclosure = new CustomerExportFileDisclosure(
            'file:export-1', 3, 2048, hash('sha256', 'export-file'), 'source:business-records', true,
        );

        self::assertSame('file:export-1', $disclosure->fileId);
        self::assertTrue($disclosure->encrypted);
        self::assertStringNotContainsString('object://', json_encode($disclosure, JSON_THROW_ON_ERROR));
    }

    public function test_malformed_or_unprotected_file_metadata_is_rejected(): void
    {
        $valid = ['file:export-1', 3, 2048, hash('sha256', 'export-file'), 'source:business-records', true];
        foreach ([
            [0 => ''],
            [1 => 0],
            [2 => -1],
            [3 => 'not-a-digest'],
            [4 => ''],
            [5 => false],
        ] as $overrides) {
            $fields = array_replace($valid, $overrides);
            try {
                new CustomerExportFileDisclosure(...$fields);
                self::fail('Malformed or unprotected export file disclosure was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export file disclosure is unavailable.', $exception->getMessage());
            }
        }
    }
}
