<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\CentralSupportKnowledgeArticleReadAuthorizer;
use App\Application\Support\KnowledgeArticleLedger;
use App\Application\Support\KnowledgeArticleState;
use App\Application\Support\SupportKnowledgeArticleReadAuthorizer;
use App\Application\Support\SupportKnowledgeArticleSearch;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class SupportKnowledgeArticleSearchTest extends TestCase
{
    use DatabaseTransactions;

    public function test_central_read_authorizer_binds_the_exact_search_projection(): void
    {
        $actor = CanonicalIdentifier::generate();
        $authority = new class implements AuthorityChangeGuard
        {
            public array $calls = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls[] = [$operation, $actor?->value, $before, $after, $reason];
            }
        };

        (new CentralSupportKnowledgeArticleReadAuthorizer($authority))->authorize(
            $actor, 'provider-a', 'customer', 'brand-a', 'search authorized knowledge',
        );

        $projection = [
            'record_family' => 'support',
            'record_type' => 'knowledge_article_search',
            'publication_scope_reference' => 'provider-a',
            'audience_reference' => 'customer',
            'brand_reference' => 'brand-a',
        ];
        self::assertSame([[
            'support_knowledge_articles.read', $actor->value, $projection, $projection,
            'search authorized knowledge',
        ]], $authority->calls);
    }

    public function test_central_read_authorizer_propagates_current_authority_denial(): void
    {
        $authority = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                throw new InvalidArgumentException('Knowledge article authority was denied.');
            }
        };

        $this->expectExceptionMessage('Knowledge article authority was denied.');
        (new CentralSupportKnowledgeArticleReadAuthorizer($authority))->authorize(
            CanonicalIdentifier::generate(), 'provider-a', 'customer', null, 'deny unauthorized search',
        );
    }

    public function test_search_returns_only_published_articles_in_the_exact_audience_and_brand(): void
    {
        $this->materialize('provider-a', 'customer', 'brand-a', 'published-key', 'Published troubleshooting article', true);
        $this->materialize('provider-a', 'customer', 'brand-a', 'draft-key', 'Draft troubleshooting article', false);
        $this->materialize('provider-b', 'customer', 'brand-a', 'other-scope-key', 'Published troubleshooting article', true);
        $this->materialize('provider-a', 'agent', 'brand-a', 'other-audience-key', 'Published troubleshooting article', true);
        $this->materialize('provider-a', 'customer', 'brand-b', 'other-brand-key', 'Published troubleshooting article', true);
        $actor = CanonicalIdentifier::generate();
        $access = new class implements SupportKnowledgeArticleReadAuthorizer
        {
            public array $requests = [];

            public function authorize(CanonicalIdentifier $actor, string $publicationScopeReference,
                string $audienceReference, ?string $brandReference, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->requests[] = [$actor->value, $publicationScopeReference, $audienceReference, $brandReference, $reason];
            }
        };

        $results = (new SupportKnowledgeArticleSearch($access))->search(
            'troubleshooting', 'provider-a', 'customer', 'brand-a', $actor, 'search authorized knowledge',
        );

        self::assertCount(1, $results);
        self::assertSame('published-key', $results[0]->articleKey);
        self::assertSame('review:evidence', $results[0]->evidenceReference);
        self::assertSame([
            [$actor->value, 'provider-a', 'customer', 'brand-a', 'search authorized knowledge'],
            [$actor->value, 'provider-a', 'customer', 'brand-a', 'search authorized knowledge'],
        ], $access->requests);
    }

    public function test_search_composes_with_central_authority_for_each_response_boundary(): void
    {
        $this->materialize('provider-a', 'customer', 'brand-a', 'central-authority-key', 'Published guide', true);
        $actor = CanonicalIdentifier::generate();
        $authority = new class implements AuthorityChangeGuard
        {
            public array $calls = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls[] = [$operation, $actor?->value, $before, $after, $reason];
            }
        };

        $results = SupportKnowledgeArticleSearch::withCentralAuthority($authority)->search(
            'Published', 'provider-a', 'customer', 'brand-a', $actor, 'search through central authority',
        );

        self::assertCount(1, $results);
        self::assertSame(2, count($authority->calls));
        foreach ($authority->calls as [$operation, $authorizedActor, $before, $after, $reason]) {
            self::assertSame('support_knowledge_articles.read', $operation);
            self::assertSame($actor->value, $authorizedActor);
            self::assertSame('provider-a', $after['publication_scope_reference']);
            self::assertSame('customer', $after['audience_reference']);
            self::assertSame('brand-a', $after['brand_reference']);
            self::assertSame($before, $after);
            self::assertSame('search through central authority', $reason);
        }
    }

    public function test_search_fails_closed_without_read_authority(): void
    {
        $this->expectExceptionMessage('Support knowledge article access is unavailable.');
        (new SupportKnowledgeArticleSearch)->search(
            'guide', 'provider-a', 'customer', null, CanonicalIdentifier::generate(), 'deny unqualified search',
        );
    }

    public function test_search_discards_results_when_exact_scope_authority_is_withdrawn_during_query(): void
    {
        $this->materialize('provider-a', 'customer', 'brand-a', 'withdrawn-access-key', 'Published article', true);
        $actor = CanonicalIdentifier::generate();
        $access = new class implements SupportKnowledgeArticleReadAuthorizer
        {
            public int $calls = 0;

            public function authorize(CanonicalIdentifier $actor, string $publicationScopeReference,
                string $audienceReference, ?string $brandReference, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->calls++;
                if ($this->calls === 2) {
                    throw new InvalidArgumentException('Support knowledge article access was withdrawn.');
                }
            }
        };

        try {
            (new SupportKnowledgeArticleSearch($access))->search(
                'Published', 'provider-a', 'customer', 'brand-a', $actor, 'search during authority withdrawal',
            );
            self::fail('Search returned content after authority withdrawal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support knowledge article access was withdrawn.', $exception->getMessage());
        }

        self::assertSame(2, $access->calls);
    }

    public function test_search_rejects_control_characters_in_reason_before_authorization(): void
    {
        $actor = CanonicalIdentifier::generate();
        $access = new class implements SupportKnowledgeArticleReadAuthorizer
        {
            public int $calls = 0;

            public function authorize(CanonicalIdentifier $actor, string $publicationScopeReference,
                string $audienceReference, ?string $brandReference, string $reason): void
            {
                $this->calls++;
            }
        };
        $search = new SupportKnowledgeArticleSearch($access);

        foreach (["line\nbreak", "line\rbreak", "nul\0byte", "control\x01byte", "del\x7Fbyte"] as $reason) {
            try {
                $search->search('guide', 'provider-a', 'customer', null, $actor, $reason);
                self::fail('A control character was accepted in a knowledge search reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support knowledge article search is unavailable.', $exception->getMessage());
            }
        }
        foreach (["gui\x01de", "gui\x7Fde"] as $query) {
            try {
                $search->search($query, 'provider-a', 'customer', null, $actor, 'valid search reason');
                self::fail('A control character was accepted in a knowledge search query.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support knowledge article search is unavailable.', $exception->getMessage());
            }
        }
        foreach (["provider-\x01a", "provider-\x7Fa"] as $scope) {
            try {
                $search->search('guide', $scope, 'customer', null, $actor, 'valid search reason');
                self::fail('A control character was accepted in a knowledge search scope.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support knowledge article reference is unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, $access->calls);
    }

    private function materialize(
        string $scope,
        string $audience,
        ?string $brand,
        string $key,
        string $title,
        bool $publish,
    ): void {
        $article = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $ledger = new KnowledgeArticleLedger;
        DB::transaction(function () use (
            $ledger, $article, $actor, $scope, $audience, $brand, $key, $title, $publish,
        ): void {
            $ledger->materializeDraft($article, $key, $key, 1, 'guide', $scope, $audience, $brand,
                $title, 'Synthetic test body for knowledge search.', 'key:'.$key, $actor, 'create test article');
            if ($publish) {
                $ledger->transition($article, 1, KnowledgeArticleState::Published, 'review:evidence', $actor,
                    'publish test article');
            }
        });
    }
}
