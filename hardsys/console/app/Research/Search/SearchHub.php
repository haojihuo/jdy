<?php

namespace App\Research\Search;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 多路搜索并发取并集（Http::pool），按归一化 URL 去重，记录每路命中数。
 * 同一 URL 被几路都搜到 => sources 里有几家，这是「互证」的第一手证据。
 */
final class SearchHub
{
    /** @var array<string, SearchProvider> */
    private array $providers = [];

    /** @param list<SearchProvider> $providers */
    public function __construct(array $providers, private readonly int $timeout = 30)
    {
        foreach ($providers as $p) {
            $this->providers[$p->name()] = $p;
        }
    }

    public static function fromConfig(?array $cfg = null): self
    {
        $cfg ??= (array) config('search');
        $enabled = (array) ($cfg['enabled'] ?? []);
        $pc = (array) ($cfg['providers'] ?? []);
        $list = [];
        foreach ($enabled as $name) {
            $p = match ($name) {
                'bocha' => new BochaSearch((array) ($pc['bocha'] ?? [])),
                'zhipu' => new ZhipuSearch((array) ($pc['zhipu'] ?? [])),
                'kimi' => new KimiSearch((array) ($pc['kimi'] ?? [])),
                default => null,
            };
            if ($p !== null && $p->configured()) {
                $list[] = $p;
            }
        }

        return new self($list, (int) ($cfg['timeout'] ?? 30));
    }

    /** @return list<string> */
    public function providerNames(): array
    {
        return array_keys($this->providers);
    }

    /**
     * @return array{results: list<array<string, mixed>>, per_provider: array<string, int|string>}
     *                                                                                             results 每项含 sources（命中它的搜索源列表）
     */
    public function search(string $query, int $count = 8): array
    {
        if ($this->providers === []) {
            return ['results' => [], 'per_provider' => []];
        }

        $timeout = $this->timeout;
        $responses = Http::pool(function (Pool $pool) use ($query, $count, $timeout): void {
            foreach ($this->providers as $name => $p) {
                $p->dispatch($pool->as($name)->acceptJson()->timeout($timeout), $query, $count);
            }
        });

        $merged = [];
        $per = [];
        foreach ($this->providers as $name => $p) {
            $resp = $responses[$name] ?? null;
            if (! $resp instanceof Response) {
                $per[$name] = 'error: '.($resp instanceof Throwable ? $resp->getMessage() : 'no response');

                continue;
            }
            if (! $resp->successful()) {
                $per[$name] = 'http '.$resp->status();
                Log::warning('search.provider_failed', ['provider' => $name, 'status' => $resp->status(), 'body' => mb_substr($resp->body(), 0, 200)]);

                continue;
            }
            try {
                $items = $p->parse($resp);
            } catch (Throwable $e) {
                $per[$name] = 'parse error';

                continue;
            }
            $per[$name] = count($items);
            foreach ($items as $it) {
                $key = $it->normalizedUrl();
                if ($key === '') {
                    continue;
                }
                if (isset($merged[$key])) {
                    $merged[$key]['sources'][] = $name;
                    if (strlen($merged[$key]['snippet']) < strlen($it->snippet)) {
                        $merged[$key]['snippet'] = $it->snippet;
                    }

                    continue;
                }
                $merged[$key] = $it->toArray() + ['sources' => [$name]];
            }
        }

        $results = array_values($merged);
        // 多家都搜到的排前面
        usort($results, fn (array $a, array $b): int => count($b['sources']) <=> count($a['sources']));

        return ['results' => $results, 'per_provider' => $per];
    }
}
