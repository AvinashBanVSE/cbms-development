<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority and exact article/version binding before lifecycle mutation. */
final readonly class AuthorizedKnowledgeArticleOperations
{
    public function __construct(
        private KnowledgeArticleLedger $ledger,
        private AuthorityChangeGuard $authority,
    ) {}

    public function createDraft(
        CanonicalIdentifier $article,
        string $articleKey,
        string $articleReference,
        int $version,
        string $articleKind,
        string $publicationScopeReference,
        string $audienceReference,
        ?string $brandReference,
        string $title,
        string $body,
        string $idempotencyKey,
        CanonicalIdentifier $author,
        string $reason,
    ): void {
        DB::transaction(function () use (
            $article, $articleKey, $articleReference, $version, $articleKind,
            $publicationScopeReference, $audienceReference, $brandReference, $title, $body,
            $idempotencyKey, $author, $reason,
        ): void {
            SecurityChangeFence::acquire();
            $this->authority->verify('support_knowledge_articles.create', $author, [], [
                'record_family' => 'support', 'record_type' => 'knowledge_article', 'record_id' => $article->value,
                'article_key' => $articleKey, 'article_reference' => $articleReference, 'version' => $version,
                'publication_scope_reference' => $publicationScopeReference,
                'state' => KnowledgeArticleState::Draft->value, 'revision' => 1,
            ], $reason);
            $this->ledger->materializeDraft(
                $article, $articleKey, $articleReference, $version, $articleKind,
                $publicationScopeReference, $audienceReference, $brandReference, $title, $body,
                $idempotencyKey, $author, $reason,
            );
        });
    }

    public function transition(
        CanonicalIdentifier $article,
        int $expectedRevision,
        KnowledgeArticleState $next,
        string $evidenceReference,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($article, $expectedRevision, $next, $evidenceReference, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $before = $this->ledger->snapshot($article);
            if (($before['revision'] ?? null) !== $expectedRevision) {
                throw new InvalidArgumentException('Support knowledge article is unavailable or stale.');
            }
            $this->authority->verify('support_knowledge_articles.transition', $actor, $before, [
                ...$before, 'state' => $next->value, 'revision' => $expectedRevision + 1,
                'evidence_reference' => $evidenceReference,
            ], $reason);

            return $this->ledger->transition($article, $expectedRevision, $next, $evidenceReference, $actor, $reason);
        });
    }
}
