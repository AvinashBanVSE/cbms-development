<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Default until the shared exact-scope read authority is connected. */
final class FailClosedSupportKnowledgeArticleReadAuthorizer implements SupportKnowledgeArticleReadAuthorizer
{
    public function authorize(CanonicalIdentifier $actor, string $publicationScopeReference,
        string $audienceReference, ?string $brandReference, string $reason): void
    {
        throw new InvalidArgumentException('Support knowledge article access is unavailable.');
    }
}
