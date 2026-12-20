<?php

namespace App\Research\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/** 智谱 Web Search API：POST /api/paas/v4/web_search {search_engine, search_query, count} */
final class ZhipuSearch implements SearchProvider
{
    public function __construct(private readonly array $cfg) {}

    public function name(): string
    {
        return 'zhipu';
    }

    public function configured(): bool
    {
        return ! empty($this->cfg['key']);
    }

    public function dispatch(PendingRequest $http, string $query, int $count): mixed
    {
        return $http->withToken((string) $this->cfg['key'])
            ->post((string) $this->cfg['url'], [
                'search_engine' => (string) ($this->cfg['engine'] ?? 'search_pro'),
                'search_query' => $query,
                'count' => $count,
            ]);
    }

    public function parse(Response $response): array
    {
        $j = $response->json();
        $out = [];
        foreach ((array) ($j['search_result'] ?? []) as $it) {
            $url = (string) ($it['link'] ?? $it['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $out[] = new SearchResult(
                'zhipu',
                (string) ($it['title'] ?? ''),
                $url,
                (string) ($it['content'] ?? ''),
                isset($it['media']) ? (string) $it['media'] : null,
                isset($it['publish_date']) ? (string) $it['publish_date'] : null,
            );
        }

        return $out;
    }
}
