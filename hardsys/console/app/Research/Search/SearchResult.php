<?php

namespace App\Research\Search;

final class SearchResult
{
    public function __construct(
        public readonly string $source,     // bocha | zhipu | kimi
        public readonly string $title,
        public readonly string $url,
        public readonly string $snippet,
        public readonly ?string $siteName = null,
        public readonly ?string $publishedAt = null,
    ) {}

    public function host(): string
    {
        return strtolower((string) parse_url($this->url, PHP_URL_HOST));
    }

    /** 用于去重的归一化 URL（去协议、去 www、去尾斜杠、去常见追踪参数）。 */
    public function normalizedUrl(): string
    {
        $u = parse_url($this->url);
        $host = preg_replace('/^www\./', '', strtolower((string) ($u['host'] ?? '')));
        $path = rtrim((string) ($u['path'] ?? ''), '/');
        $query = '';
        if (! empty($u['query'])) {
            parse_str($u['query'], $q);
            foreach (array_keys($q) as $k) {
                if (preg_match('/^(utm_|spm$|from$|src$|ref$)/i', (string) $k)) {
                    unset($q[$k]);
                }
            }
            ksort($q);
            $query = $q ? '?'.http_build_query($q) : '';
        }

        return $host.$path.$query;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'title' => $this->title,
            'url' => $this->url,
            'snippet' => $this->snippet,
            'site_name' => $this->siteName,
            'published_at' => $this->publishedAt,
        ];
    }
}
