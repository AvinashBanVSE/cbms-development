<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonSerializable;

/** Customer-facing export inventory, distinct from the complete preservation archive. */
final readonly class CustomerExportManifest implements JsonSerializable
{
    /** @param list<mixed> $selectedTypeIds
     * @param  array<string, mixed>  $includedCounts
     * @param  list<mixed>  $intentionallyOmittedReferences
     * @param  list<mixed>  $missingOrFailedReferences
     * @param  list<mixed>  $files
     * @param  list<mixed>  $provenanceReferences
     */
    public function __construct(
        public CanonicalIdentifier $packageId,
        public CanonicalIdentifier $operationId,
        public string $requestSelectionFingerprint,
        public string $authorizedContext,
        public string $scopeReference,
        public string $schemaVersion,
        public array $selectedTypeIds,
        public array $includedCounts,
        public array $intentionallyOmittedReferences,
        public array $missingOrFailedReferences,
        public DateTimeImmutable $sourceCutoff,
        public DateTimeImmutable $generatedAt,
        public array $files,
        public array $provenanceReferences,
        public ?CustomerExportManifestVerification $verification = null,
    ) {
        if ($packageId->value === $operationId->value
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $authorizedContext) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $scopeReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,49}$/D', $schemaVersion) !== 1
            || $selectedTypeIds === []
            || $generatedAt < $sourceCutoff
            || ! self::uniqueNonEmpty($selectedTypeIds)
            || ! self::uniqueReferences($intentionallyOmittedReferences)
            || ! self::uniqueReferences($missingOrFailedReferences)
            || ! self::uniqueReferences($provenanceReferences)
            || self::overlap($intentionallyOmittedReferences, $missingOrFailedReferences)) {
            throw new InvalidArgumentException('Customer export manifest is unavailable.');
        }

        foreach ($selectedTypeIds as $typeId) {
            if (! is_string($typeId) || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $typeId) !== 1) {
                throw new InvalidArgumentException('Customer export manifest type inventory is unavailable.');
            }
        }
        $canonicalTypes = $selectedTypeIds;
        sort($canonicalTypes, SORT_STRING);
        if ($canonicalTypes !== $selectedTypeIds
            || ! hash_equals($requestSelectionFingerprint, CustomerExportRequestLifecycle::selectionFingerprint(
                $authorizedContext,
                $scopeReference,
                $schemaVersion,
                $canonicalTypes,
                $sourceCutoff,
            ))) {
            throw new InvalidArgumentException('Customer export manifest selection is not bound to its request.');
        }
        foreach ($includedCounts as $typeId => $count) {
            if (! in_array($typeId, $selectedTypeIds, true) || ! is_int($count) || $count < 0) {
                throw new InvalidArgumentException('Customer export manifest count inventory is unavailable.');
            }
        }
        foreach ($selectedTypeIds as $typeId) {
            if (! array_key_exists($typeId, $includedCounts)) {
                throw new InvalidArgumentException('Customer export manifest count inventory is unavailable.');
            }
        }
        $fileIds = [];
        foreach ($files as $file) {
            if (! $file instanceof CustomerExportFile || isset($fileIds[$file->fileId])) {
                throw new InvalidArgumentException('Customer export manifest file inventory is unavailable.');
            }
            $fileIds[$file->fileId] = true;
        }
        if ($verification !== null
            && ($verification->verifiedAt < $this->generatedAt || ! $verification->passedFor($this->fingerprint()))) {
            throw new InvalidArgumentException('Customer export manifest verification is not bound to a passing manifest.');
        }
    }

    public function fingerprint(): string
    {
        $files = [];
        foreach ($this->files as $file) {
            if (! $file instanceof CustomerExportFile) {
                throw new InvalidArgumentException('Customer export manifest file inventory is unavailable.');
            }
            $files[] = [
                $file->fileId,
                $file->objectReferenceForAuthorizedRetrieval()->key(),
                $file->objectVersion,
                $file->contentLength,
                $file->sha256,
                $file->provenanceReference,
                $file->encrypted,
                $file->encryptionKeyReferenceForInternalVerification(),
            ];
        }

        return hash('sha256', json_encode([
            $this->packageId->value,
            $this->operationId->value,
            $this->requestSelectionFingerprint,
            $this->authorizedContext,
            $this->scopeReference,
            $this->schemaVersion,
            $this->selectedTypeIds,
            $this->includedCounts,
            $this->intentionallyOmittedReferences,
            $this->missingOrFailedReferences,
            $this->sourceCutoff->format('Y-m-d\\TH:i:s.uP'),
            $this->generatedAt->format('Y-m-d\\TH:i:s.uP'),
            $files,
            $this->provenanceReferences,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function withVerification(CustomerExportManifestVerification $verification): self
    {
        if (! $verification->passedFor($this->fingerprint())) {
            throw new InvalidArgumentException('Customer export manifest verification did not pass.');
        }

        return new self(
            $this->packageId,
            $this->operationId,
            $this->requestSelectionFingerprint,
            $this->authorizedContext,
            $this->scopeReference,
            $this->schemaVersion,
            $this->selectedTypeIds,
            $this->includedCounts,
            $this->intentionallyOmittedReferences,
            $this->missingOrFailedReferences,
            $this->sourceCutoff,
            $this->generatedAt,
            $this->files,
            $this->provenanceReferences,
            $verification,
        );
    }

    public function isVerified(): bool
    {
        return $this->verification !== null && $this->verification->passedFor($this->fingerprint());
    }

    public function correspondsToRequest(CustomerExportRequestPlan $request): bool
    {
        return $this->operationId->value === $request->operationId->value
            && $this->requestSelectionFingerprint === $request->selectionFingerprint
            && $this->authorizedContext === $request->authorizedContext
            && $this->scopeReference === $request->scopeReference
            && $this->schemaVersion === $request->schemaVersion
            && $this->selectedTypeIds === $request->selectedTypeIds
            && $this->sourceCutoff == $request->sourceCutoff;
    }

    public function isCompleteForAuthorizedScope(): bool
    {
        return $this->missingOrFailedReferences === [];
    }

    /** Default serialization is status-only; scoped metadata requires an explicit authorized response. */
    /** @return array<string, bool> */
    public function jsonSerialize(): array
    {
        return [
            'verified' => $this->isVerified(),
            'complete_for_authorized_scope' => $this->isCompleteForAuthorizedScope(),
        ];
    }

    /** @param list<mixed> $references */
    private static function uniqueNonEmpty(array $references): bool
    {
        $seen = [];
        foreach ($references as $reference) {
            if (! is_string($reference) || trim($reference) === '' || isset($seen[$reference])) {
                return false;
            }
            $seen[$reference] = true;
        }

        return true;
    }

    /** @param list<mixed> $references */
    private static function uniqueReferences(array $references): bool
    {
        if (! self::uniqueNonEmpty($references)) {
            return false;
        }
        foreach ($references as $reference) {
            if (! is_string($reference)
                || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** @param list<mixed> $left
     * @param  list<mixed>  $right
     */
    private static function overlap(array $left, array $right): bool
    {
        $rightSet = [];
        foreach ($right as $reference) {
            if (is_string($reference)) {
                $rightSet[$reference] = true;
            }
        }
        foreach ($left as $reference) {
            if (is_string($reference) && isset($rightSet[$reference])) {
                return true;
            }
        }

        return false;
    }
}
