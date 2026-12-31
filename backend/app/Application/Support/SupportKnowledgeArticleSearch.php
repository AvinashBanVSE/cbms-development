<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Exact-scope search over published Support knowledge, with no inferred audience or brand fallback. */
final readonly class SupportKnowledgeArticleSearch
{
    public function __construct(
        private SupportKnowledgeArticleReadAuthorizer $access = new FailClosedSupportKnowledgeArticleReadAuthorizer,
    ) {}

    /** Compose the production search boundary with the consuming central authority contract. */
    public static function withCentralAuthority(AuthorityChangeGuard $authority): self
    {
        return new self(new CentralSupportKnowledgeArticleReadAuthorizer($authority));
    }

    /** @return list<KnowledgeArticleSearchResult> */
    public function search(
        string $query,
        string $publicationScopeReference,
        string $audienceReference,
        ?string $brandReference,
        CanonicalIdentifier $actor,
        string $reason,
        int $maximumResults = 20,
    ): array {
        foreach ([$publicationScopeReference, $audienceReference] as $reference) {
            $this->requireReference($reference);
        }
        if ($brandReference !== null) {
            $this->requireReference($brandReference);
        }
        if ($query === '' || trim($query) !== $query || mb_strlen($query) > 100
            || preg_match('/[\x00-\x1F\x7F]/', $query) === 1
            || $reason === '' || trim($reason) !== $reason
            || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $maximumResults < 1 || $maximumResults > 50) {
            throw new InvalidArgumentException('Support knowledge article search is unavailable.');
        }

        return DB::transaction(function () use (
            $query, $publicationScopeReference, $audienceReference, $brandReference, $actor, $reason, $maximumResults,
        ): array {
            SecurityChangeFence::acquire();
            $this->access->authorize($actor, $publicationScopeReference, $audienceReference, $brandReference, $reason);
            $pattern = '%'.addcslashes($query, '\\%_').'%';
            $queryBuilder = DB::table('support_knowledge_articles')
                ->where('state', KnowledgeArticleState::Published->value)
                ->where('publication_scope_reference', $publicationScopeReference)
                ->where('audience_reference', $audienceReference)
                ->where(function ($builder) use ($pattern): void {
                    $builder->where('title', 'ilike', $pattern)->orWhere('body', 'ilike', $pattern);
                });
            if ($brandReference === null) {
                $queryBuilder->whereNull('brand_reference');
            } else {
                $queryBuilder->where('brand_reference', $brandReference);
            }
            $rows = $queryBuilder->orderBy('article_kind')->orderBy('title')->orderBy('article_reference')
                ->limit($maximumResults + 1)->get([
                    'id', 'article_key', 'article_reference', 'version', 'article_kind',
                    'publication_scope_reference', 'audience_reference', 'brand_reference',
                    'title', 'body', 'evidence_reference',
                ]);
            if ($rows->count() > $maximumResults) {
                throw new InvalidArgumentException('Support knowledge article search requires a narrower query.');
            }

            $results = array_map(static fn (object $row): KnowledgeArticleSearchResult => new KnowledgeArticleSearchResult(
                CanonicalIdentifier::fromString(DatabaseRow::string($row, 'id')),
                DatabaseRow::string($row, 'article_key'),
                DatabaseRow::string($row, 'article_reference'),
                DatabaseRow::integer($row, 'version'),
                DatabaseRow::string($row, 'article_kind'),
                DatabaseRow::string($row, 'publication_scope_reference'),
                DatabaseRow::string($row, 'audience_reference'),
                DatabaseRow::nullableString($row, 'brand_reference'),
                DatabaseRow::string($row, 'title'),
                DatabaseRow::string($row, 'body'),
                DatabaseRow::string($row, 'evidence_reference'),
            ), $rows->all());
            // Revalidate exact scope authority at the response boundary while publication changes remain fenced.
            $this->access->authorize($actor, $publicationScopeReference, $audienceReference, $brandReference, $reason);

            return $results;
        }, 3);
    }

    private function requireReference(string $reference): void
    {
        if ($reference === '' || trim($reference) !== $reference || mb_strlen($reference) > 150
            || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            throw new InvalidArgumentException('Support knowledge article reference is unavailable.');
        }
    }
}
