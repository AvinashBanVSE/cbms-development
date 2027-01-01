<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Computed deadline bound to its definition, immutable policy version and selected boundary. */
final readonly class RetentionDeadline
{
    public function __construct(
        public CanonicalIdentifier $definitionId,
        public string $logicalPolicyKey,
        public string $policyVersionReference,
        public RetentionPolicyBoundary $boundary,
        public DateTimeImmutable $anchorAtUtc,
        public RetentionPeriod $period,
        public DateTimeImmutable $deadlineAtUtc,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-z][a-z0-9_.-]{1,99}$/D', $logicalPolicyKey) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $policyVersionReference) !== 1
            || $anchorAtUtc->getTimezone()->getName() !== 'UTC'
            || $deadlineAtUtc->getTimezone()->getName() !== 'UTC'
            || $deadlineAtUtc < $anchorAtUtc) {
            throw new InvalidArgumentException('Retention deadline evidence is unavailable.');
        }
    }
}
