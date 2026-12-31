<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;

/** Authorizes one exact knowledge audience, publication scope and optional brand projection. */
interface SupportKnowledgeArticleReadAuthorizer
{
    public function authorize(
        CanonicalIdentifier $actor,
        string $publicationScopeReference,
        string $audienceReference,
        ?string $brandReference,
        string $reason,
    ): void;
}
