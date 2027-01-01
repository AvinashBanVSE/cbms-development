<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Current effective published version evidence for one exact retention definition. */
final readonly class RetentionPolicyEffectiveVersionBinding
{
    public function __construct(
        public CanonicalIdentifier $definitionId,
        public string $versionReference,
        public RetentionPolicyVersionState $state,
        public ?bool $effectiveNow,
        public string $selectionEvidenceReference,
    ) {
        if (! self::isSafeRequiredReference($versionReference)
            || ! self::isSafeRequiredReference($selectionEvidenceReference)) {
            throw new InvalidArgumentException('Retention policy effective version is unavailable.');
        }
    }

    public function appliesTo(RetentionPolicyDefinition $definition): bool
    {
        return $this->definitionId->value === $definition->definitionId->value
            && in_array($this->versionReference, $definition->versionReferences, true)
            && $this->state === RetentionPolicyVersionState::Published
            && $this->effectiveNow === true;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->definitionId->value,
            $this->versionReference,
            $this->state->value,
            $this->effectiveNow,
            $this->selectionEvidenceReference,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
