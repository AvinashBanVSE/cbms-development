<?php

declare(strict_types=1);

namespace App\Application\Approval;

/** Server-resolved request facts. Callers cannot use this value object to supply authority claims. */
final readonly class ApprovalResolutionContext
{
    /**
     * @param  list<string>  $roleReferences
     * @param  list<string>  $beneficiaryReferences
     * @param  array<string,mixed>  $facts
     */
    private function __construct(
        public string $actorReference,
        public string $accountContext,
        public string $businessContext,
        public string $operation,
        public string $targetReference,
        public array $roleReferences = [],
        public array $beneficiaryReferences = [],
        public array $facts = [],
        public bool $protectedOwner = false,
        public string $governingEntity = '',
    ) {}

    /**
     * The owning authentication/authorization integration is the only source of this object.
     * Approval never accepts actor, role, beneficiary, owner or condition claims directly from a
     * request payload; GF-04D supplies this boundary from its verified server context.
     *
     * @param  list<string>  $roleReferences
     * @param  list<string>  $beneficiaryReferences
     * @param  array<string,mixed>  $facts
     */
    public static function fromVerifiedFacts(
        string $actorReference,
        string $accountContext,
        string $businessContext,
        string $operation,
        string $targetReference,
        array $roleReferences = [],
        array $beneficiaryReferences = [],
        array $facts = [],
        bool $protectedOwner = false,
        string $governingEntity = '',
    ): self {
        foreach ([$actorReference, $accountContext, $businessContext, $operation, $targetReference] as $reference) {
            if (! self::validReference($reference)) {
                throw new \InvalidArgumentException('Invalid verified approval context.');
            }
        }
        if (($governingEntity !== '' && ! self::validReference($governingEntity))
            || ! self::validReferences($roleReferences) || ! self::validReferences($beneficiaryReferences)) {
            throw new \InvalidArgumentException('Invalid verified approval context.');
        }

        return new self($actorReference, $accountContext, $businessContext, $operation, $targetReference,
            array_values(array_unique($roleReferences)), array_values(array_unique($beneficiaryReferences)),
            $facts, $protectedOwner, $governingEntity);
    }

    private static function validReference(string $reference): bool
    {
        return $reference !== '' && mb_check_encoding($reference, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F]/', $reference) !== 1;
    }

    /** @param array<array-key, mixed> $references */
    private static function validReferences(array $references): bool
    {
        foreach ($references as $reference) {
            if (! is_string($reference) || ! self::validReference($reference)) {
                return false;
            }
        }

        return true;
    }
}
