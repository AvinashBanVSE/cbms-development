<?php

declare(strict_types=1);

namespace App\Application\Approval;

use InvalidArgumentException;

/** One policy-qualified frozen quorum requirement. Candidate identities are resolved separately by the reviewer binding. */
final readonly class ApprovalStage
{
    /** @param list<array{kind:string,reference:string}> $reviewerSelectors */
    public function __construct(
        public string $key,
        public int $ordinal,
        public int $requiredCount,
        public array $reviewerSelectors,
        public string $mode = 'count',
        public string $reviewerConstraint = 'distinct_per_stage',
        public string $policyId = '',
        public int $policyVersion = 0,
    ) {
        if (! self::validKey($key) || $ordinal < 0 || $requiredCount < 1
            || ! self::validReviewerSelectors($reviewerSelectors)
            || ! in_array($mode, ['single', 'multiple', 'parallel', 'sequential', 'one_of_two', 'all_eligible', 'count'], true)
            || ! in_array($reviewerConstraint, ['distinct_per_stage', 'distinct_across_request', 'same_across_stages'], true)
            || ($mode === 'single' && $requiredCount !== 1)
            || ($mode === 'one_of_two' && $requiredCount !== 1)) {
            throw new InvalidArgumentException('Invalid approval stage.');
        }
        $seen = [];
        foreach ($reviewerSelectors as $selector) {
            $identity = $selector['kind'].':'.$selector['reference'];
            if (isset($seen[$identity])) {
                throw new InvalidArgumentException('Duplicate reviewer selector.');
            }
            $seen[$identity] = true;
        }
    }

    public function qualifiedKey(): string
    {
        if ($this->policyId === '' || $this->policyVersion < 1) {
            throw new InvalidArgumentException('Approval stage is missing policy identity.');
        }

        return $this->policyId.':'.$this->policyVersion.':'.$this->key;
    }

    public function qualified(): self
    {
        if ($this->policyId !== '' && $this->policyVersion > 0) {
            return $this;
        }

        throw new InvalidArgumentException('Approval stage must be qualified by its policy.');
    }

    public function forPolicy(string $policyId, int $policyVersion): self
    {
        return new self($this->key, $this->ordinal, $this->requiredCount, $this->reviewerSelectors,
            $this->mode, $this->reviewerConstraint, $policyId, $policyVersion);
    }

    public function validateCandidateCount(int $count): void
    {
        if ($count < $this->requiredCount || ($this->mode === 'one_of_two' && $count !== 2)
            || ($this->mode === 'all_eligible' && $count !== $this->requiredCount)) {
            throw new InvalidArgumentException('Approval stage quorum is not feasible.');
        }
    }

    private static function validKey(string $key): bool
    {
        return trim($key) !== '' && mb_check_encoding($key, 'UTF-8') && mb_strlen($key, 'UTF-8') <= 100
            && preg_match('/[\x00-\x1F\x7F]/', $key) !== 1;
    }

    private static function validReference(string $reference): bool
    {
        return trim($reference) !== '' && mb_check_encoding($reference, 'UTF-8') && mb_strlen($reference, 'UTF-8') <= 150
            && preg_match('/[\x00-\x1F\x7F]/', $reference) !== 1;
    }

    private static function validReviewerSelectors(mixed $selectors): bool
    {
        if (! is_array($selectors) || ! array_is_list($selectors)) {
            return false;
        }

        foreach ($selectors as $selector) {
            if (! is_array($selector) || ! isset($selector['kind'], $selector['reference'])
                || count($selector) !== 2 || ! is_string($selector['kind']) || ! is_string($selector['reference'])
                || ! in_array($selector['kind'], ['user', 'role'], true) || ! self::validReference($selector['reference'])) {
                return false;
            }
        }

        return true;
    }
}
