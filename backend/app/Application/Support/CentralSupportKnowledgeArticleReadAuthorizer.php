<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;

/** Binds knowledge search to the current central authority for its exact projection. */
final readonly class CentralSupportKnowledgeArticleReadAuthorizer implements SupportKnowledgeArticleReadAuthorizer
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function authorize(
        CanonicalIdentifier $actor,
        string $publicationScopeReference,
        string $audienceReference,
        ?string $brandReference,
        string $reason,
    ): void {
        $projection = [
            'record_family' => 'support',
            'record_type' => 'knowledge_article_search',
            'publication_scope_reference' => $publicationScopeReference,
            'audience_reference' => $audienceReference,
            'brand_reference' => $brandReference,
        ];

        $this->authority->verify(
            'support_knowledge_articles.read',
            $actor,
            $projection,
            $projection,
            $reason,
        );
    }
}
