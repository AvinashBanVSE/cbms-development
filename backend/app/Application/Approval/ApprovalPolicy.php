<?php

declare(strict_types=1);

namespace App\Application\Approval;

use InvalidArgumentException;

/** Stable policy identity and versioned, source-scoped configuration. */
final readonly class ApprovalPolicy
{
    /**
     * @param  array<string,mixed>  $targetBoundary
     * @param  list<ApprovalCondition>  $conditions
     * @param  list<ApprovalStage>  $stages
     * @param  array<string,mixed>  $provenance
     */
    public function __construct(
        public string $id,
        public string $governingEntity,
        public string $accountContext,
        public string $businessContext,
        public ApprovalPolicySource $source,
        public ?string $subjectReference,
        public string $operation,
        public array $targetBoundary,
        public array $conditions,
        public array $stages,
        public int $version,
        public ApprovalPolicyState $state,
        public string $creatorReference,
        public array $provenance = [],
        public string $conditionJoiner = 'AND',
    ) {
        if ($id === '' || ! self::validReference($governingEntity) || ! self::validReference($accountContext)
            || ! self::validReference($businessContext) || ! self::validReference($operation)
            || $version < 1 || ! self::validReference($creatorReference)
            || ! in_array($conditionJoiner, ['AND', 'OR'], true)) {
            throw new InvalidArgumentException('Invalid approval policy identity.');
        }
        if ($subjectReference !== null && ! self::validReference($subjectReference)) {
            throw new InvalidArgumentException('Approval policy subject reference is invalid.');
        }
        if ($source === ApprovalPolicySource::ROLE && $subjectReference === null) {
            throw new InvalidArgumentException('Role policy requires a role reference.');
        }
        if ($source === ApprovalPolicySource::USER && $subjectReference === null) {
            throw new InvalidArgumentException('User policy requires a user reference.');
        }
        $targetBoundaryKeys = array_keys($targetBoundary);
        if (array_diff($targetBoundaryKeys, ['target']) !== []
            || (array_key_exists('target', $targetBoundary)
                && (! is_string($targetBoundary['target']) || ! self::validReference($targetBoundary['target'])))) {
            throw new InvalidArgumentException('Approval policy target boundary is unavailable.');
        }
        if (! self::validCollections($conditions, $stages)) {
            throw new InvalidArgumentException('Invalid approval policy structure.');
        }
        if ($stages === [] && $this->isRequired()) {
            throw new InvalidArgumentException('Approval Required policy needs a stage.');
        }
        $keys = [];
        foreach ($conditions as $condition) {
            $keys[] = $condition->key;
        }
        if (count($keys) !== count(array_unique($keys))) {
            throw new InvalidArgumentException('Duplicate approval condition.');
        }
        $ordinals = [];
        foreach ($stages as $stage) {
            $ordinals[] = $stage->ordinal;
        }
        if (count($ordinals) !== count(array_unique($ordinals))) {
            throw new InvalidArgumentException('Duplicate approval stage.');
        }
        foreach ($stages as $stage) {
            if ($stage->policyId !== '' || $stage->policyVersion !== 0) {
                throw new InvalidArgumentException('Policy stages must be locally defined before qualification.');
            }
        }
    }

    public function isRequired(): bool
    {
        return $this->stages !== [];
    }

    public function matches(ApprovalResolutionContext $context): bool
    {
        if ($this->state !== ApprovalPolicyState::ACTIVE || $this->operation !== $context->operation
            || $this->accountContext !== $context->accountContext || $this->businessContext !== $context->businessContext) {
            return false;
        }
        $governingEntity = $context->governingEntity !== '' ? $context->governingEntity : $context->businessContext;
        if ($this->governingEntity !== $governingEntity) {
            return false;
        }
        if ($this->source === ApprovalPolicySource::USER && $this->subjectReference !== $context->actorReference) {
            return false;
        }
        if ($this->source === ApprovalPolicySource::ROLE && ! in_array($this->subjectReference, $context->roleReferences, true)) {
            return false;
        }
        if ($this->targetBoundary === []) {
            return true;
        }
        $target = $this->targetBoundary['target'] ?? null;

        return $target === null || $target === $context->targetReference;
    }

    public function specificity(): int
    {
        return count($this->targetBoundary) + ($this->subjectReference === null ? 0 : 1);
    }

    private static function validReference(string $reference): bool
    {
        return trim($reference) !== '' && mb_check_encoding($reference, 'UTF-8')
            && mb_strlen($reference, 'UTF-8') <= 150 && preg_match('/[\x00-\x1F\x7F]/', $reference) !== 1;
    }

    private static function validCollections(mixed $conditions, mixed $stages): bool
    {
        return is_array($conditions) && array_is_list($conditions)
            && array_filter($conditions, static fn (mixed $condition): bool => ! $condition instanceof ApprovalCondition) === []
            && is_array($stages) && array_is_list($stages)
            && array_filter($stages, static fn (mixed $stage): bool => ! $stage instanceof ApprovalStage) === [];
    }
}
