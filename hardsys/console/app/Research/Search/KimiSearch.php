<?php

namespace App\Research\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/** Kimi 联网搜索 REST：POST /v1/tools/search {text_query}（注意参数名是 text_query） */
final class KimiSearch implements SearchProvider
{
    public function __construct(private readonly array $cfg) {}

    public function name(): string
    {
        return 'kimi';
    }

    public function configured(): bool
    {
        return ! empty($this->cfg['key']);
    }

    public function dispatch(PendingRequest $http, string $query, int $count): mixed
    {
        return $http->withToken((string) $this->cfg['key'])
            ->post((string) $this->cfg['search_url'], ['text_query' => $query]);
    }

    public function parse(Response $response): array
    {
        $j = $response->json();
        $out = [];
        foreach ((array) ($j['search_results'] ?? []) as $it) {
            $url = (string) ($it['url'] ?? $it['link'] ?? '');
            if ($url === '') {
                continue;
            }
            $out[] = new SearchResult(
                'kimi',
                (string) ($it['title'] ?? ''),
                $url,
                (string) ($it['snippet'] ?? $it['content'] ?? ''),
                isset($it['site_name']) ? (string) $it['site_name'] : null,
                isset($it['date']) ? (string) $it['date'] : null,
            );
        }

        return $out;
    }
}
