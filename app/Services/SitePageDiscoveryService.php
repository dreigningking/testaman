<?php

namespace App\Services;

use App\Models\Project;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class SitePageDiscoveryService
{
    private const MAX_HTML_BYTES = 2_097_152; // 2 MB

    private const POOL_CONCURRENCY = 6;

    private const REQUEST_TIMEOUT_SECONDS = 6;

    private const CACHE_TTL_MINUTES = 30;

    /**
     * @var list<string>
     */
    private const IGNORED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'ico', 'bmp', 'avif',
        'css', 'js', 'mjs', 'cjs', 'map', 'ts', 'tsx',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv',
        'zip', 'tar', 'gz', 'rar', '7z',
        'mp4', 'webm', 'mov', 'avi', 'mp3', 'wav', 'ogg',
        'woff', 'woff2', 'ttf', 'eot', 'otf',
        'xml', 'json', 'rss', 'atom', 'txt',
    ];

    /**
     * @var list<string>
     */
    private const IGNORED_PATH_FRAGMENTS = [
        '/logout',
        '/signout',
        '/sign-out',
        '/wp-json',
        '/wp-content',
        '/wp-includes',
        '/cdn-cgi',
    ];

    /**
     * @return array{
     *     crawl_id: string,
     *     pages: list<array<string, mixed>>,
     *     total_scanned: int,
     *     max_pages: int,
     *     remaining_queued: int,
     *     has_more: bool
     * }
     */
    public function startScan(
        int $userId,
        Project $project,
        string $baseUrl,
        int $batchSize = 25,
        int $maxPages = 100,
    ): array {
        $allowLocal = app()->isLocal();
        $normalizedBase = $this->normalizeUrl($baseUrl);
        if ($normalizedBase === null) {
            throw new InvalidArgumentException('Enter a valid http:// or https:// website URL.');
        }

        $this->assertSafeUrl($normalizedBase, $allowLocal);

        $parsed = parse_url($normalizedBase);
        $scheme = mb_strtolower((string) ($parsed['scheme'] ?? 'https'));
        $host = mb_strtolower((string) ($parsed['host'] ?? ''));
        $port = isset($parsed['port']) ? ":{$parsed['port']}" : '';
        $origin = "{$scheme}://{$host}{$port}";

        $batchSize = max(5, min($batchSize, 30));
        $maxPages = max(10, min($maxPages, 100));

        $frontier = [$normalizedBase];
        $discoveredSet = [$normalizedBase => true];

        // Seed frontier from robots.txt + sitemap.xml
        $sitemapUrls = $this->discoverSitemapUrls($origin, $host, $allowLocal, $maxPages * 3);
        foreach ($sitemapUrls as $sitemapUrl) {
            if (! isset($discoveredSet[$sitemapUrl])) {
                $discoveredSet[$sitemapUrl] = true;
                $frontier[] = $sitemapUrl;
            }
        }

        $crawlId = Str::uuid()->toString();
        $state = [
            'origin' => $origin,
            'allowed_host' => $host,
            'visited' => [],
            'frontier' => $frontier,
            'discovered_set' => $discoveredSet,
            'max_pages' => $maxPages,
            'scanned_count' => 0,
            'batch_size' => $batchSize,
        ];

        $batchPages = $this->runPool($project, $state, $batchSize, $allowLocal);

        Cache::put($this->cacheKey($userId, $project->id, $crawlId), $state, now()->addMinutes(self::CACHE_TTL_MINUTES));

        return [
            'crawl_id' => $crawlId,
            'pages' => $batchPages,
            'total_scanned' => $state['scanned_count'],
            'max_pages' => $state['max_pages'],
            'remaining_queued' => count($state['frontier']),
            'has_more' => count($state['frontier']) > 0 && $state['scanned_count'] < $state['max_pages'],
        ];
    }

    /**
     * @return array{
     *     crawl_id: string,
     *     pages: list<array<string, mixed>>,
     *     total_scanned: int,
     *     max_pages: int,
     *     remaining_queued: int,
     *     has_more: bool
     * }
     */
    public function continueScan(
        int $userId,
        Project $project,
        string $crawlId,
        ?int $batchSize = null,
    ): array {
        $cacheKey = $this->cacheKey($userId, $project->id, $crawlId);
        $state = Cache::get($cacheKey);

        if (! is_array($state)) {
            throw new InvalidArgumentException('This scan session has expired. Start a fresh domain scan.');
        }

        $allowLocal = app()->isLocal();
        $effectiveBatch = max(5, min($batchSize ?? (int) ($state['batch_size'] ?? 25), 30));

        $batchPages = $this->runPool($project, $state, $effectiveBatch, $allowLocal);

        Cache::put($cacheKey, $state, now()->addMinutes(self::CACHE_TTL_MINUTES));

        return [
            'crawl_id' => $crawlId,
            'pages' => $batchPages,
            'total_scanned' => $state['scanned_count'],
            'max_pages' => $state['max_pages'],
            'remaining_queued' => count($state['frontier']),
            'has_more' => count($state['frontier']) > 0 && $state['scanned_count'] < $state['max_pages'],
        ];
    }

    /**
     * @param  list<string>  $rawUrls
     * @return list<array<string, mixed>>
     */
    public function inspectUrls(Project $project, array $rawUrls, bool $fetchMetadata = true): array
    {
        $allowLocal = app()->isLocal();
        $existingUrls = $this->existingProjectUrlSet($project);

        $normalizedUrls = [];
        $seen = [];

        foreach ($rawUrls as $rawUrl) {
            $trimmed = trim($rawUrl);
            if ($trimmed === '') {
                continue;
            }

            $normalized = $this->normalizeUrl($trimmed);
            if ($normalized === null) {
                throw new InvalidArgumentException("Invalid URL: {$trimmed}");
            }

            $this->assertSafeUrl($normalized, $allowLocal);

            if (! isset($seen[$normalized])) {
                $seen[$normalized] = true;
                $normalizedUrls[] = $normalized;
            }

            if (count($normalizedUrls) >= 100) {
                break;
            }
        }

        if ($normalizedUrls === []) {
            return [];
        }

        if (! $fetchMetadata) {
            return array_map(fn (string $url): array => [
                'url' => $url,
                'title' => $this->titleFromUrl($url),
                'description' => null,
                'image' => null,
                'features' => null,
                'suggested_sections' => [],
                'already_imported' => isset($existingUrls[$url]),
            ], $normalizedUrls);
        }

        $results = [];
        foreach (array_chunk($normalizedUrls, self::POOL_CONCURRENCY) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk): void {
                foreach ($chunk as $index => $url) {
                    $pool->as((string) $index)
                        ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                        ->withHeaders([
                            'User-Agent' => 'TestamanPageDiscovery/1.0',
                            'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                        ])
                        ->withoutRedirecting()
                        ->get($url);
                }
            });

            foreach ($chunk as $index => $url) {
                $response = $responses[(string) $index] ?? null;
                $parsed = $this->buildFallbackEntry($url, $existingUrls);

                if ($response instanceof Response && $response->successful() && $this->isHtmlResponse($response)) {
                    $html = substr($response->body(), 0, self::MAX_HTML_BYTES);
                    $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
                    $extracted = $this->extractMetadataFromHtml($html, $url, $host);
                    $finalUrl = $extracted['url'];
                    $parsed = [
                        ...$extracted,
                        'already_imported' => isset($existingUrls[$finalUrl]) || isset($existingUrls[$url]),
                    ];
                }

                $results[] = $parsed;
            }
        }

        return $results;
    }

    public function normalizeUrl(string $rawUrl): ?string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return null;
        }

        if (! preg_match('#^https?://#i', $trimmed)) {
            $trimmed = 'https://'.$trimmed;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = mb_strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = mb_strtolower($parts['host']);
        $port = '';
        if (isset($parts['port'])) {
            $p = (int) $parts['port'];
            if (! (($scheme === 'http' && $p === 80) || ($scheme === 'https' && $p === 443))) {
                $port = ":{$p}";
            }
        }

        $path = $parts['path'] ?? '/';
        $path = preg_replace('#/+#', '/', $path) ?: '/';
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        $query = '';
        if (! empty($parts['query'])) {
            parse_str($parts['query'], $queryParams);
            foreach (array_keys($queryParams) as $key) {
                $lowerKey = mb_strtolower((string) $key);
                if (str_starts_with($lowerKey, 'utm_') || in_array($lowerKey, ['fbclid', 'gclid', 'ref', 'mc_cid', 'mc_eid'], true)) {
                    unset($queryParams[$key]);
                }
            }
            if ($queryParams !== []) {
                ksort($queryParams);
                $query = '?'.http_build_query($queryParams);
            }
        }

        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    public function assertSafeUrl(string $url, bool $allowLocal = false): void
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException('Enter a valid http:// or https:// website URL.');
        }

        $scheme = mb_strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only http:// and https:// URLs are supported.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('URLs containing embedded credentials are not allowed.');
        }

        if ($allowLocal) {
            return;
        }

        $host = mb_strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Local or internal hostnames cannot be scanned in production.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new InvalidArgumentException('Private or reserved IP addresses cannot be scanned.');
            }

            return;
        }

        $ips = @gethostbynamel($host);
        if (is_array($ips)) {
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new InvalidArgumentException('This domain resolves to a private or reserved IP address and cannot be scanned.');
                }
            }
        }

        if (function_exists('dns_get_record')) {
            $aaaaRecords = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaaRecords)) {
                foreach ($aaaaRecords as $record) {
                    $ipv6 = $record['ipv6'] ?? null;
                    if (is_string($ipv6)
                        && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                        throw new InvalidArgumentException('This domain resolves to a private IPv6 address and cannot be scanned.');
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<array<string, mixed>>
     */
    private function runPool(Project $project, array &$state, int $batchSize, bool $allowLocal): array
    {
        $existingUrls = $this->existingProjectUrlSet($project);
        $allowedHost = (string) $state['allowed_host'];
        $maxPages = (int) $state['max_pages'];
        $batchPages = [];
        $batchSeenCanonical = [];

        $remainingAllowance = max(0, $maxPages - (int) $state['scanned_count']);
        $targetForPool = min($batchSize, $remainingAllowance);

        if ($targetForPool <= 0 || $state['frontier'] === []) {
            return [];
        }

        $toFetch = [];
        while (count($toFetch) < $targetForPool && $state['frontier'] !== []) {
            $candidate = array_shift($state['frontier']);
            if (! is_string($candidate) || isset($state['visited'][$candidate])) {
                continue;
            }
            $state['visited'][$candidate] = true;
            $toFetch[] = $candidate;
        }

        foreach (array_chunk($toFetch, self::POOL_CONCURRENCY) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk): void {
                foreach ($chunk as $index => $url) {
                    $pool->as((string) $index)
                        ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                        ->withHeaders([
                            'User-Agent' => 'TestamanPageDiscovery/1.0',
                            'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                        ])
                        ->withoutRedirecting()
                        ->get($url);
                }
            });

            foreach ($chunk as $index => $url) {
                $response = $responses[(string) $index] ?? null;
                if (! $response instanceof Response) {
                    continue;
                }

                // Follow safe same-host redirects (up to 1 hop queued into frontier if not visited)
                if ($response->redirect()) {
                    $location = $response->header('Location');
                    if (is_string($location) && $location !== '') {
                        $resolvedRedirect = $this->resolveRelativeUrl($location, $url, $allowedHost);
                        if ($resolvedRedirect !== null && ! isset($state['discovered_set'][$resolvedRedirect])) {
                            try {
                                $this->assertSafeUrl($resolvedRedirect, $allowLocal);
                                $state['discovered_set'][$resolvedRedirect] = true;
                                array_unshift($state['frontier'], $resolvedRedirect);
                            } catch (InvalidArgumentException) {
                                // Ignore unsafe redirect target
                            }
                        }
                    }

                    continue;
                }

                if (! $response->successful() || ! $this->isHtmlResponse($response)) {
                    continue;
                }

                $html = substr($response->body(), 0, self::MAX_HTML_BYTES);
                $extracted = $this->extractMetadataFromHtml($html, $url, $allowedHost);
                $canonicalUrl = $extracted['url'];

                if (! isset($batchSeenCanonical[$canonicalUrl]) && ! isset($state['visited']["canonical:{$canonicalUrl}"])) {
                    $state['visited']["canonical:{$canonicalUrl}"] = true;
                    $batchSeenCanonical[$canonicalUrl] = true;
                    $state['scanned_count']++;

                    $batchPages[] = [
                        ...$extracted,
                        'already_imported' => isset($existingUrls[$canonicalUrl]) || isset($existingUrls[$url]),
                    ];
                }

                // Queue newly discovered same-host links into frontier for subsequent pools
                $links = $this->extractSameHostLinks($html, $url, $allowedHost);
                foreach ($links as $link) {
                    if (! isset($state['discovered_set'][$link]) && count($state['discovered_set']) < 600) {
                        $state['discovered_set'][$link] = true;
                        $state['frontier'][] = $link;
                    }
                }
            }
        }

        return $batchPages;
    }

    /**
     * @return list<string>
     */
    private function discoverSitemapUrls(string $origin, string $allowedHost, bool $allowLocal, int $limit): array
    {
        $sitemapCandidates = ["{$origin}/sitemap.xml", "{$origin}/sitemap_index.xml"];

        try {
            $robotsResponse = Http::timeout(4)
                ->withHeaders(['User-Agent' => 'TestamanPageDiscovery/1.0'])
                ->withoutRedirecting()
                ->get("{$origin}/robots.txt");

            if ($robotsResponse->successful()) {
                if (preg_match_all('/^\s*Sitemap:\s*(\S+)/mi', $robotsResponse->body(), $matches)) {
                    foreach ($matches[1] as $sitemapUrl) {
                        $normalized = $this->normalizeUrl($sitemapUrl);
                        if ($normalized !== null && mb_strtolower((string) parse_url($normalized, PHP_URL_HOST)) === $allowedHost) {
                            array_unshift($sitemapCandidates, $normalized);
                        }
                    }
                }
            }
        } catch (Throwable) {
            // robots.txt is optional
        }

        $sitemapCandidates = array_values(array_unique($sitemapCandidates));
        $urls = [];
        $seen = [];
        $visitedSitemaps = [];
        $childSitemaps = [];

        foreach ($sitemapCandidates as $sitemapUrl) {
            if (count($urls) >= $limit || isset($visitedSitemaps[$sitemapUrl])) {
                continue;
            }
            $visitedSitemaps[$sitemapUrl] = true;

            $this->parseSitemapInto($sitemapUrl, $allowedHost, $allowLocal, $urls, $seen, $childSitemaps, $limit);
            if ($urls !== [] || $childSitemaps !== []) {
                break;
            }
        }

        foreach (array_slice($childSitemaps, 0, 2) as $childSitemap) {
            if (count($urls) >= $limit || isset($visitedSitemaps[$childSitemap])) {
                continue;
            }
            $visitedSitemaps[$childSitemap] = true;
            $dummyChildren = [];
            $this->parseSitemapInto($childSitemap, $allowedHost, $allowLocal, $urls, $seen, $dummyChildren, $limit);
        }

        return $urls;
    }

    /**
     * @param  list<string>  $urls
     * @param  array<string, true>  $seen
     * @param  list<string>  $childSitemaps
     */
    private function parseSitemapInto(
        string $sitemapUrl,
        string $allowedHost,
        bool $allowLocal,
        array &$urls,
        array &$seen,
        array &$childSitemaps,
        int $limit,
    ): void {
        try {
            $this->assertSafeUrl($sitemapUrl, $allowLocal);
            $response = Http::timeout(4)
                ->withHeaders(['User-Agent' => 'TestamanPageDiscovery/1.0'])
                ->withoutRedirecting()
                ->get($sitemapUrl);

            if (! $response->successful()) {
                return;
            }

            $body = substr($response->body(), 0, self::MAX_HTML_BYTES);
            if (! str_contains($body, '<loc>')) {
                return;
            }

            $isIndex = str_contains($body, '<sitemapindex');
            if (preg_match_all('/<loc>\s*(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?\s*<\/loc>/is', $body, $matches)) {
                foreach ($matches[1] as $loc) {
                    if (count($urls) >= $limit) {
                        break;
                    }

                    $decoded = html_entity_decode(trim($loc), ENT_QUOTES | ENT_XML1, 'UTF-8');
                    $normalized = $this->normalizeUrl($decoded);
                    if ($normalized === null) {
                        continue;
                    }

                    $locHost = mb_strtolower((string) parse_url($normalized, PHP_URL_HOST));
                    if ($locHost !== $allowedHost) {
                        continue;
                    }

                    if ($isIndex) {
                        $childSitemaps[] = $normalized;
                    } elseif ($this->isCrawlablePageUrl($normalized) && ! isset($seen[$normalized])) {
                        $seen[$normalized] = true;
                        $urls[] = $normalized;
                    }
                }
            }
        } catch (Throwable) {
            // Sitemap parsing is best-effort
        }
    }

    /**
     * @return array{
     *     url: string,
     *     title: string,
     *     description: ?string,
     *     image: ?string,
     *     features: ?string,
     *     suggested_sections: list<array{title: string, description: ?string}>
     * }
     */
    private function extractMetadataFromHtml(string $html, string $fetchedUrl, string $allowedHost): array
    {
        $dom = new DOMDocument;
        $previousLibxml = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxml);

        $xpath = new DOMXPath($dom);

        // Canonical URL (same-host only)
        $resolvedUrl = $fetchedUrl;
        $canonicalNode = $xpath->query('//link[translate(@rel,"CANONICAL","canonical")="canonical"]/@href')?->item(0);
        if ($canonicalNode && trim($canonicalNode->nodeValue) !== '') {
            $candidateCanonical = $this->resolveRelativeUrl($canonicalNode->nodeValue, $fetchedUrl, $allowedHost);
            if ($candidateCanonical !== null) {
                $resolvedUrl = $candidateCanonical;
            }
        }

        // Title: <title> or <h1> or URL slug
        $rawTitle = $this->cleanText($xpath->query('//title')?->item(0)?->textContent ?? '');
        $h1Title = $this->cleanText($xpath->query('//h1')?->item(0)?->textContent ?? '');
        $title = $rawTitle !== '' ? $rawTitle : ($h1Title !== '' ? $h1Title : $this->titleFromUrl($resolvedUrl));
        $title = Str::limit($title, 250, '');

        // Description: meta description, og:description, or first main paragraph
        $description = $this->firstMetaContent($xpath, [
            '//meta[translate(@name,"DESCRIPTION","description")="description"]/@content',
            '//meta[translate(@property,"OG:DESCRIPTION","og:description")="og:description"]/@content',
            '//meta[translate(@name,"TWITTER:DESCRIPTION","twitter:description")="twitter:description"]/@content',
        ]);

        if ($description === null) {
            $pNodes = $xpath->query('//main//p | //article//p | //body//p');
            if ($pNodes) {
                foreach ($pNodes as $pNode) {
                    $text = $this->cleanText($pNode->textContent ?? '');
                    if (mb_strlen($text) >= 25) {
                        $description = Str::limit($text, 400);
                        break;
                    }
                }
            }
        } else {
            $description = Str::limit($description, 500);
        }

        // Preview image: og:image or twitter:image
        $image = $this->firstMetaContent($xpath, [
            '//meta[translate(@property,"OG:IMAGE","og:image")="og:image"]/@content',
            '//meta[translate(@name,"TWITTER:IMAGE","twitter:image")="twitter:image"]/@content',
        ]);
        if ($image !== null) {
            $resolvedImage = $this->resolveAnyHttpUrl($image, $resolvedUrl);
            $image = ($resolvedImage !== null && mb_strlen($resolvedImage) <= 2048) ? $resolvedImage : null;
        }

        // Suggested sections from main <h2> / <h3> headings
        $suggestedSections = $this->extractSuggestedSections($xpath);

        // Draft features summary from interactive elements
        $featureHints = [];
        $formCount = $xpath->query('//form')?->length ?? 0;
        if ($formCount > 0) {
            $featureHints[] = $formCount === 1 ? '1 interactive form' : "{$formCount} interactive forms";
        }
        $searchInputs = $xpath->query('//input[@type="search" or contains(translate(@name,"SEARCH","search"),"search") or contains(translate(@placeholder,"SEARCH","search"),"search")]')?->length ?? 0;
        if ($searchInputs > 0) {
            $featureHints[] = 'Search input';
        }
        $navCount = $xpath->query('//nav')?->length ?? 0;
        if ($navCount > 0) {
            $featureHints[] = 'Navigation menu';
        }
        if ($suggestedSections !== []) {
            $topHeadingTitles = array_slice(array_column($suggestedSections, 'title'), 0, 5);
            $featureHints[] = 'Key sections: '.implode(', ', $topHeadingTitles);
        }

        return [
            'url' => $resolvedUrl,
            'title' => $title,
            'description' => $description,
            'image' => $image,
            'features' => $featureHints !== [] ? Str::limit(implode(' · ', $featureHints), 1000) : null,
            'suggested_sections' => $suggestedSections,
        ];
    }

    /**
     * @return list<array{title: string, description: ?string}>
     */
    private function extractSuggestedSections(DOMXPath $xpath): array
    {
        $nodes = $xpath->query('//main//h2 | //main//h3 | //article//h2 | //section//h2');
        if (! $nodes || $nodes->length === 0) {
            $nodes = $xpath->query('//body//h2 | //body//h3');
        }

        if (! $nodes) {
            return [];
        }

        $sections = [];
        $seen = [];

        foreach ($nodes as $node) {
            if (count($sections) >= 20) {
                break;
            }

            if ($this->isInsideIgnoredLandmark($node)) {
                continue;
            }

            $headingText = $this->cleanText($node->textContent ?? '');
            if (mb_strlen($headingText) < 2 || mb_strlen($headingText) > 140) {
                continue;
            }

            $key = mb_strtolower($headingText);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $snippet = null;
            $sibling = $node->nextSibling;
            $steps = 0;
            while ($sibling && $steps < 4) {
                if ($sibling instanceof DOMElement) {
                    $tagName = mb_strtolower($sibling->tagName);
                    if (in_array($tagName, ['h1', 'h2', 'h3', 'h4'], true)) {
                        break;
                    }
                    if ($tagName === 'p') {
                        $text = $this->cleanText($sibling->textContent ?? '');
                        if (mb_strlen($text) >= 15) {
                            $snippet = Str::limit($text, 240);
                            break;
                        }
                    }
                }
                $sibling = $sibling->nextSibling;
                $steps++;
            }

            $sections[] = [
                'title' => $headingText,
                'description' => $snippet,
            ];
        }

        return $sections;
    }

    /**
     * @return list<string>
     */
    private function extractSameHostLinks(string $html, string $currentUrl, string $allowedHost): array
    {
        $dom = new DOMDocument;
        $previousLibxml = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxml);

        $xpath = new DOMXPath($dom);
        $anchors = $xpath->query('//a[@href]/@href');
        if (! $anchors) {
            return [];
        }

        $links = [];
        $seen = [];

        foreach ($anchors as $hrefAttr) {
            $href = trim((string) $hrefAttr->nodeValue);
            if ($href === ''
                || str_starts_with($href, '#')
                || preg_match('/^(mailto|tel|javascript|data|blob):/i', $href)) {
                continue;
            }

            $resolved = $this->resolveRelativeUrl($href, $currentUrl, $allowedHost);
            if ($resolved === null || ! $this->isCrawlablePageUrl($resolved) || isset($seen[$resolved])) {
                continue;
            }

            $seen[$resolved] = true;
            $links[] = $resolved;
        }

        return $links;
    }

    private function resolveRelativeUrl(string $href, string $baseUrl, string $allowedHost): ?string
    {
        $resolved = $this->resolveAnyHttpUrl($href, $baseUrl);
        if ($resolved === null) {
            return null;
        }

        $normalized = $this->normalizeUrl($resolved);
        if ($normalized === null) {
            return null;
        }

        $host = mb_strtolower((string) parse_url($normalized, PHP_URL_HOST));

        return $host === $allowedHost ? $normalized : null;
    }

    private function resolveAnyHttpUrl(string $href, string $baseUrl): ?string
    {
        $href = trim($href);
        if ($href === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }

        $base = parse_url($baseUrl);
        if (! is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }

        $scheme = $base['scheme'];
        $host = $base['host'];
        $port = isset($base['port']) ? ":{$base['port']}" : '';

        if (str_starts_with($href, '//')) {
            return "{$scheme}:{$href}";
        }

        if (str_starts_with($href, '/')) {
            return "{$scheme}://{$host}{$port}{$href}";
        }

        $basePath = $base['path'] ?? '/';
        $dir = str_ends_with($basePath, '/') ? $basePath : dirname($basePath).'/';
        $combinedPath = $this->collapseDotSegments($dir.$href);

        return "{$scheme}://{$host}{$port}{$combinedPath}";
    }

    private function collapseDotSegments(string $path): string
    {
        $parts = explode('?', $path, 2);
        $rawPath = $parts[0];
        $query = isset($parts[1]) ? '?'.$parts[1] : '';

        $segments = explode('/', $rawPath);
        $resolved = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($resolved);
            } else {
                $resolved[] = $segment;
            }
        }

        return '/'.implode('/', $resolved).$query;
    }

    private function isCrawlablePageUrl(string $url): bool
    {
        $path = mb_strtolower((string) parse_url($url, PHP_URL_PATH));

        foreach (self::IGNORED_PATH_FRAGMENTS as $fragment) {
            if (str_contains($path, $fragment)) {
                return false;
            }
        }

        $extension = mb_strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension !== '' && in_array($extension, self::IGNORED_EXTENSIONS, true)) {
            return false;
        }

        return true;
    }

    private function isHtmlResponse(Response $response): bool
    {
        $contentType = mb_strtolower((string) $response->header('Content-Type'));

        return $contentType === ''
            || str_contains($contentType, 'text/html')
            || str_contains($contentType, 'application/xhtml+xml');
    }

    /**
     * @param  list<string>  $queries
     */
    private function firstMetaContent(DOMXPath $xpath, array $queries): ?string
    {
        foreach ($queries as $query) {
            $node = $xpath->query($query)?->item(0);
            if ($node) {
                $value = $this->cleanText((string) $node->nodeValue);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    private function isInsideIgnoredLandmark(\DOMNode $node): bool
    {
        $parent = $node->parentNode;
        while ($parent instanceof DOMElement) {
            $tag = mb_strtolower($parent->tagName);
            if (in_array($tag, ['nav', 'footer', 'header', 'aside'], true)) {
                return true;
            }
            $parent = $parent->parentNode;
        }

        return false;
    }

    private function cleanText(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    private function titleFromUrl(string $url): string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        if ($path === '') {
            return 'Homepage';
        }

        $segments = explode('/', $path);
        $last = end($segments) ?: 'Page';
        $cleaned = preg_replace('/[-_]+/', ' ', urldecode($last)) ?? $last;

        return Str::title(trim($cleaned)) ?: 'Page';
    }

    /**
     * @return array<string, true>
     */
    private function existingProjectUrlSet(Project $project): array
    {
        $set = [];
        $urls = $project->pages()->whereNotNull('url')->pluck('url');
        foreach ($urls as $url) {
            $normalized = $this->normalizeUrl((string) $url);
            if ($normalized !== null) {
                $set[$normalized] = true;
            }
        }

        return $set;
    }

    /**
     * @param  array<string, true>  $existingUrls
     * @return array<string, mixed>
     */
    private function buildFallbackEntry(string $url, array $existingUrls): array
    {
        return [
            'url' => $url,
            'title' => $this->titleFromUrl($url),
            'description' => null,
            'image' => null,
            'features' => null,
            'suggested_sections' => [],
            'already_imported' => isset($existingUrls[$url]),
        ];
    }

    private function cacheKey(int $userId, int $projectId, string $crawlId): string
    {
        return "site_crawl:{$userId}:{$projectId}:{$crawlId}";
    }
}
