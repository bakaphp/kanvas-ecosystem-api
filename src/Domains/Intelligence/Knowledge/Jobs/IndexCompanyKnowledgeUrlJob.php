<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Knowledge\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Knowledge\DataTransferObject\KnowledgeScope;
use Kanvas\Intelligence\Knowledge\Enums\KnowledgeUrlScopeEnum;
use Kanvas\Intelligence\Knowledge\Research\DataTransferObject\CollectedPages;
use Kanvas\Intelligence\Knowledge\Research\Services\WebsitePageCollector;
use Kanvas\Intelligence\Knowledge\Services\CompanyKnowledgeService;
use Kanvas\Intelligence\Knowledge\Services\KnowledgeComponents;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A page, or every page under a URL's path, added as company knowledge: fetched through the same
 * collector as the website research, so the SSRF guard applies. Each page is
 * its own source named by its URL, so re-adding replaces in place and a hit names the page it came
 * from. The outcome is written back to the company's URL list for the screen.
 */
final class IndexCompanyKnowledgeUrlJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string QUEUE = 'onboarding';

    public int $tries = 1;

    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
        public readonly Users $user,
        public readonly string $url,
        public readonly KnowledgeUrlScopeEnum $scope = KnowledgeUrlScopeEnum::PAGE,
        public readonly int $maxPages = 1,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);
        $knowledge = new CompanyKnowledgeService();

        if (! KnowledgeComponents::knowledgeEnabled($this->app)) {
            $this->fail($knowledge, 'knowledge_disabled');

            return;
        }

        $collector = new WebsitePageCollector($this->app);
        if ($this->scope === KnowledgeUrlScopeEnum::SITE && ! $collector->canCollectSite()) {
            $this->fail($knowledge, 'site_crawl_unavailable');

            return;
        }

        try {
            $pages = $this->scope === KnowledgeUrlScopeEnum::SITE
                ? $collector->collectSite($this->url, $this->maxPages)
                : $collector->collectOne($this->url);
            if ($pages->pages === []) {
                $empty = $this->scope === KnowledgeUrlScopeEnum::SITE ? 'site_empty' : 'page_empty';
                $this->fail($knowledge, $empty);

                return;
            }

            $this->index($knowledge, $pages);
        } catch (Throwable $exception) {
            report($exception);
            // The message can name a resolved private address or a vendor's internals.
            $this->fail($knowledge, 'page_not_reachable');
        }
    }

    private function index(CompanyKnowledgeService $knowledge, CollectedPages $pages): void
    {
        $byUrl = array_column($pages->pages, 'content', 'url');
        $urls = array_keys($byUrl);
        $previous = (array) ($knowledge->findUrl($this->company, $this->url)['page_urls'] ?? []);

        // Recorded before indexing, so a run that dies halfway leaves no indexed page the entry cannot prune.
        $knowledge->recordUrl($this->company, $this->url, [
            'page_urls' => array_values(array_unique([...$previous, ...$urls])),
        ]);

        $scope = KnowledgeScope::forTenant($this->app->getId(), $this->company->getId());
        $indexer = KnowledgeComponents::indexer($this->app);
        $chunks = 0;
        foreach ($byUrl as $url => $content) {
            $chunks += $indexer->indexDocument(
                $scope,
                CompanyKnowledgeService::SOURCE_TYPE_URL,
                (string) $url,
                $content,
            );
        }

        $vanished = array_values(array_diff($previous, $urls));
        if ($vanished !== []) {
            PruneCompanyKnowledgeJob::dispatchSync(
                $this->app,
                $this->company,
                CompanyKnowledgeService::SOURCE_TYPE_URL,
                $vanished,
            );
        }

        $knowledge->recordUrl($this->company, $this->url, [
            'status' => 'indexed',
            'chunks' => $chunks,
            'pages' => count($urls),
            'page_urls' => $urls,
            'indexed_at' => Carbon::now()->toIso8601String(),
            'error' => null,
        ]);
    }

    private function fail(CompanyKnowledgeService $knowledge, string $code): void
    {
        $knowledge->recordUrl($this->company, $this->url, ['status' => 'failed', 'error' => $code]);
    }
}
