<?php

namespace App\Research\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/** 博查 Web Search API：POST /v1/web-search {query, count, summary, freshness} */
final class BochaSearch implements SearchProvider
{
    public function __construct(private readonly array $cfg) {}

    public function name(): string
    {
        return 'bocha';
    }

    public function configured(): bool
    {
        return ! empty($this->cfg['key']);
    }

    public function dispatch(PendingRequest $http, string $query, int $count): mixed
    {
        return $http->withToken((string) $this->cfg['key'])
            ->post((string) $this->cfg['url'], ['query' => $query, 'count' => $count, 'summary' => true]);
    }

    public function parse(Response $response): array
    {
        $j = $response->json();
        $items = (array) ($j['data']['webPages']['value'] ?? []);
        $out = [];
        foreach ($items as $it) {
            $url = (string) ($it['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $out[] = new SearchResult(
                'bocha',
                (string) ($it['name'] ?? ''),
                $url,
                (string) ($it['summary'] ?? $it['snippet'] ?? ''),
                isset($it['siteName']) ? (string) $it['siteName'] : null,
                isset($it['datePublished']) ? (string) $it['datePublished'] : null,
            );
        }

        return $out;
    }
}
