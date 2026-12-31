<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;

/** Published, authorized article projection for Support search and article views. */
final readonly class KnowledgeArticleSearchResult
{
    public function __construct(
        public CanonicalIdentifier $id,
        public string $articleKey,
        public string $articleReference,
        public int $version,
        public string $kind,
        public string $publicationScopeReference,
        public string $audienceReference,
        public ?string $brandReference,
        public string $title,
        public string $body,
        public string $evidenceReference,
    ) {}
}
