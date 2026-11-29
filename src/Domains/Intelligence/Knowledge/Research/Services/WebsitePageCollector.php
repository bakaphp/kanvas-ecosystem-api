<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Knowledge\Research\Services;

use Baka\Http\SafeUrl;
use Baka\Http\SafeUrlFetcher;
use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Onboarding\Support\WebsiteUrl;
use Kanvas\Connectors\Jina\Client as JinaClient;
use Kanvas\Connectors\Tavily\Client as TavilyClient;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Knowledge\Research\DataTransferObject\CollectedPages;

/**
 * Tavily (map, then extract) when the app has a key, Jina on the home page when it only has that one,
 * a direct fetch otherwise. Every path starts with the SSRF check, so a private host never reaches a
 * vendor either.
 */
class WebsitePageCollector
{
    public const int MAX_PAGES = 12;
    public const int MAX_PAGE_CHARS = 6_000;

    /** The research cap keeps the onboarding prompt small; an indexed page is chunked, so it can be long. */
    public const int KNOWLEDGE_PAGE_CHARS = 60_000;

    private const int EXTRACT_BATCH = 20;
    private const int SITE_MAP_DEPTH = 3;
    private const int SITE_MAP_OVERSAMPLE = 2;

    /** Path keywords in the order they earn a slot; an unmatched path only fills what is left. */
    private const array PATH_PRIORITY = [
        'about',
        'services',
        'products',
        'pricing',
        'contact',
        'team',
        'faq',
        'locations',
        'company',
        'solutions',
    ];

    public function __construct(private readonly Apps $app)
    {
    }

    public function collect(string $website): CollectedPages
    {
        $home = $this->safeUrl($website);
        $tavily = $this->tavily();
        if ($tavily !== null) {
            return new CollectedPages($home, 'tavily', $this->viaTavily($tavily, $home));
        }

        return $this->singlePage($home, self::MAX_PAGE_CHARS);
    }

    /**
     * One page, no site map: Tavily extracts just that URL, the other paths already read one page.
     */
    public function collectOne(string $url): CollectedPages
    {
        $url = $this->safeUrl($url);
        $tavily = $this->tavily();
        if ($tavily !== null) {
            $pages = $this->extractedPages(
                (array) ($tavily->extract([$url])['results'] ?? []),
                self::KNOWLEDGE_PAGE_CHARS,
                asUrl: $url,
            );

            return new CollectedPages($url, 'tavily', array_slice($pages, 0, 1));
        }

        return $this->singlePage($url, self::KNOWLEDGE_PAGE_CHARS);
    }

    public function canCollectSite(): bool
    {
        return $this->tavily() !== null;
    }

    /**
     * Every page under the URL's path on the same host, up to $maxPages. Only Tavily can list a
     * site, so there is no fallback: check canCollectSite() first.
     *
     * @throws ValidationException when the app has no Tavily key
     */
    public function collectSite(string $url, int $maxPages): CollectedPages
    {
        $root = $this->safeUrl($url);
        $tavily = new TavilyClient($this->app);
        // The map covers the whole host, so it asks for more than the cap: pages outside the path are dropped.
        $mapped = (array) ($tavily->map($root, [
            'max_depth' => self::SITE_MAP_DEPTH,
            'limit' => $maxPages * self::SITE_MAP_OVERSAMPLE,
        ])['results'] ?? []);

        $pages = [];
        foreach (array_chunk($this->pagesUnder($root, $mapped, $maxPages), self::EXTRACT_BATCH) as $batch) {
            $extracted = (array) ($tavily->extract($batch)['results'] ?? []);
            $pages = [...$pages, ...$this->extractedPages($extracted, self::KNOWLEDGE_PAGE_CHARS)];
        }

        return new CollectedPages($root, 'tavily', $pages);
    }

    private function safeUrl(string $website): string
    {
        $url = WebsiteUrl::withScheme($website);
        SafeUrl::assertSafe($url);

        return rtrim($url, '/');
    }

    private function tavily(): ?TavilyClient
    {
        try {
            return new TavilyClient($this->app);
        } catch (ValidationException) {
            return null;
        }
    }

    private function singlePage(string $url, int $maxChars): CollectedPages
    {
        try {
            $jina = new JinaClient($this->app);
        } catch (ValidationException) {
            $jina = null;
        }

        if ($jina !== null) {
            return new CollectedPages($url, 'jina', $this->viaJina($jina, $url, $maxChars));
        }

        return new CollectedPages($url, 'direct', $this->viaDirectFetch($url, $maxChars));
    }

    /**
     * @return list<array{url: string, title: ?string, content: string}>
     */
    private function viaTavily(TavilyClient $client, string $home): array
    {
        $mapped = (array) ($client->map($home, ['limit' => 50])['results'] ?? []);
        $extracted = (array) ($client->extract($this->pickUrls($home, $mapped))['results'] ?? []);

        return array_slice($this->extractedPages($extracted, self::MAX_PAGE_CHARS), 0, self::MAX_PAGES);
    }

    /**
     * Tavily extract results as pages. `$asUrl` names every page with the requested URL instead of
     * the one Tavily reports back, so a single knowledge page keeps the name its entry is keyed by.
     *
     * @param array<array-key, mixed> $results
     * @return list<array{url: string, title: ?string, content: string}>
     */
    private function extractedPages(array $results, int $maxChars, ?string $asUrl = null): array
    {
        $pages = [];
        foreach ($results as $result) {
            $page = $this->page(
                $asUrl ?? (string) ($result['url'] ?? ''),
                $result['title'] ?? null,
                (string) ($result['raw_content'] ?? ''),
                $maxChars
            );
            if ($page !== null) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    /**
     * @return list<array{url: string, title: ?string, content: string}>
     */
    private function viaJina(JinaClient $client, string $home, int $maxChars): array
    {
        $data = $client->read($home);
        $page = $this->page(
            $home,
            $data['title'] ?? null,
            (string) ($data['content'] ?? ''),
            $maxChars
        );

        return $page === null ? [] : [$page];
    }

    /**
     * @return list<array{url: string, title: ?string, content: string}>
     */
    private function viaDirectFetch(string $home, int $maxChars): array
    {
        $html = SafeUrlFetcher::fetch($home);
        $title = preg_match('#<title[^>]*>(.*?)</title>#is', $html, $match) === 1
            ? Str::trimToNull(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            : null;
        $body = (string) preg_replace('#<(script|style|noscript)\b[^>]*>.*?</\1>#is', '', $html);
        $page = $this->page(
            $home,
            $title,
            Str::htmlToText($body),
            $maxChars
        );

        return $page === null ? [] : [$page];
    }

    /**
     * The home page plus the best MAX_PAGES - 1 others on the same host.
     *
     * @param list<mixed> $mapped
     * @return list<string>
     */
    private function pickUrls(string $home, array $mapped): array
    {
        $ranked = [];
        foreach ($this->mappedOnHost($home, $mapped) as $candidate) {
            $ranked[$candidate] = $this->pathRank(strtolower((string) parse_url($candidate, PHP_URL_PATH)));
        }

        asort($ranked);

        return [$home, ...array_slice(array_keys($ranked), 0, self::MAX_PAGES - 1)];
    }

    /**
     * The root first, then mapped pages at the root's path or below it: `/normativas` keeps
     * `/normativas/ley-64-00` and drops `/normativas-2019` and `/noticias`.
     *
     * @param list<mixed> $mapped
     * @return list<string>
     */
    private function pagesUnder(string $root, array $mapped, int $limit): array
    {
        $prefix = rtrim((string) parse_url($root, PHP_URL_PATH), '/');
        $urls = [$root];
        foreach ($this->mappedOnHost($root, $mapped) as $candidate) {
            $path = rtrim((string) parse_url($candidate, PHP_URL_PATH), '/');
            if ($prefix === '' || $path === $prefix || str_starts_with($path, $prefix . '/')) {
                $urls[] = $candidate;
            }
        }

        return array_slice($urls, 0, $limit);
    }

    /**
     * Mapped URLs on the start URL's host, without fragments or a trailing slash, deduplicated,
     * the start URL itself left out.
     *
     * @param list<mixed> $mapped
     * @return list<string>
     */
    private function mappedOnHost(string $start, array $mapped): array
    {
        $host = WebsiteUrl::host($start);
        $urls = [];
        foreach ($mapped as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $candidate = rtrim(strtok($candidate, '#'), '/');
            if ($candidate === $start || WebsiteUrl::host($candidate) !== $host) {
                continue;
            }
            $urls[$candidate] = true;
        }

        return array_keys($urls);
    }

    private function pathRank(string $path): int
    {
        foreach (self::PATH_PRIORITY as $rank => $keyword) {
            if (str_contains($path, $keyword)) {
                return $rank;
            }
        }

        return count(self::PATH_PRIORITY);
    }

    /**
     * @return array{url: string, title: ?string, content: string}|null
     */
    private function page(
        string $url,
        mixed $title,
        string $content,
        int $maxChars
    ): ?array {
        $content = trim($content);
        if ($url === '' || $content === '') {
            return null;
        }

        return [
            'url' => rtrim($url, '/'),
            'title' => is_string($title) ? Str::trimToNull($title) : null,
            'content' => mb_substr($content, 0, $maxChars),
        ];
    }
}
