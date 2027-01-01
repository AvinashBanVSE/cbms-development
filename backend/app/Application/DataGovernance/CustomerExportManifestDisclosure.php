<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use InvalidArgumentException;

/** Explicit authorized projection; never serializes internal file object references. */
final readonly class CustomerExportManifestDisclosure
{
    /** @param list<string> $selectedTypeIds
     * @param  array<string, int>  $includedCounts
     * @param  list<string>  $intentionallyOmittedReferences
     * @param  list<string>  $missingOrFailedReferences
     * @param  list<CustomerExportFileDisclosure>  $files
     */
    public function __construct(
        public string $packageId,
        public string $authorizedContext,
        public string $scopeReference,
        public string $schemaVersion,
        public array $selectedTypeIds,
        public array $includedCounts,
        public array $intentionallyOmittedReferences,
        public array $missingOrFailedReferences,
        public string $sourceCutoff,
        public string $generatedAt,
        public array $files,
        public bool $completeForAuthorizedScope,
    ) {}

    public static function fromVerifiedManifest(
        CustomerExportManifest $manifest,
        CustomerExportManifestDisclosureEvidence $evidence,
    ): self {
        if (! $manifest->isVerified() || ! $evidence->passesFor($manifest)) {
            throw new InvalidArgumentException('Customer export manifest disclosure is unavailable.');
        }

        $files = [];
        foreach ($manifest->files as $file) {
            if (! $file instanceof CustomerExportFile) {
                throw new InvalidArgumentException('Customer export manifest disclosure is unavailable.');
            }
            $files[] = new CustomerExportFileDisclosure(
                $file->fileId,
                $file->objectVersion,
                $file->contentLength,
                $file->sha256,
                $file->provenanceReference,
                $file->encrypted,
            );
        }

        $selectedTypeIds = [];
        foreach ($manifest->selectedTypeIds as $typeId) {
            if (! is_string($typeId)) {
                throw new InvalidArgumentException('Customer export manifest disclosure is unavailable.');
            }
            $selectedTypeIds[] = $typeId;
        }
        $includedCounts = [];
        foreach ($manifest->includedCounts as $typeId => $count) {
            if (! is_int($count)) {
                throw new InvalidArgumentException('Customer export manifest disclosure is unavailable.');
            }
            $includedCounts[$typeId] = $count;
        }
        $omitted = self::references($manifest->intentionallyOmittedReferences);
        $missingOrFailed = self::references($manifest->missingOrFailedReferences);

        return new self(
            $manifest->packageId->value,
            $manifest->authorizedContext,
            $manifest->scopeReference,
            $manifest->schemaVersion,
            $selectedTypeIds,
            $includedCounts,
            $omitted,
            $missingOrFailed,
            $manifest->sourceCutoff->format('Y-m-d\TH:i:s.uP'),
            $manifest->generatedAt->format('Y-m-d\TH:i:s.uP'),
            $files,
            $manifest->isCompleteForAuthorizedScope(),
        );
    }

    /** @param list<mixed> $references
     * @return list<string>
     */
    private static function references(array $references): array
    {
        $result = [];
        foreach ($references as $reference) {
            if (! is_string($reference)) {
                throw new InvalidArgumentException('Customer export manifest disclosure is unavailable.');
            }
            $result[] = $reference;
        }

        return $result;
    }
}
