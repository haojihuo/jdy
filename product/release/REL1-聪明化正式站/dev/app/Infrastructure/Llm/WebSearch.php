<?php

namespace App\Infrastructure\Llm;

use App\Infrastructure\DeepSeek\DeepSeekException;
use Illuminate\Support\Facades\Http;

/**
 * Kimi 联网搜索（「search」用途链里第一个配了密钥的 Kimi 端点）。两种接法，config ai_models.research.driver 选：
 *
 *  tools（默认）：POST {base}/tools/search  body {text_query, limit}
 *       → {search_results: [{title, url, site_name, date, snippet, chunks: [{text, score}]}]}
 *       官方文档 platform.kimi.com/docs/guide/use-web-search（2026-12 核对），按次计费，返回 200 且有结果才计费。
 *
 *  builtin：$web_search 内置工具的调用回合（旧文档的接法，2026-12 官方文档已不再列出，留作兼容）：
 *       1. tools=[{type: builtin_function, function: {name: $web_search}}]，模型回 finish_reason=tool_calls，
 *          tool_calls[].function.name = $web_search，arguments 是一段 JSON；
 *       2. 把 assistant 消息原样追加，再追加 {role: tool, tool_call_id, name: $web_search, content: <arguments 原样>}；
 *       3. 再请求一次，模型带着搜索结果作答。要求关闭思考（这里 effort 传空）。
 *       这种接法拿不到结构化的来源列表，只能从回答里抽链接。
 */
class WebSearch
{
    public function __construct(private readonly ModelRegistry $registry, private readonly ModelHealth $health) {}

    public function endpoint(): ?Endpoint
    {
        foreach ($this->health->order('search', $this->registry->chain('search')) as $e) {
            if ($e->provider === 'kimi' && $this->registry->hasKey($e)) {
                return $e;
            }
        }

        return null;
    }

    public function available(): bool
    {
        return $this->endpoint() !== null;
    }

    /**
     * @return array{results: list<array{title: string, url: string, snippet: string, site_name: ?string, date: ?string}>, endpoint: string, answer: ?string}
     *
     * @throws DeepSeekException
     */
    public function search(string $query, int $limit = 6): array
    {
        $e = $this->endpoint();
        if ($e === null) {
            throw new DeepSeekException('没有配置 Kimi，联网搜索不可用。');
        }
        $driver = (string) config('ai_models.research.driver', 'tools');

        try {
            $out = $driver === 'builtin' ? $this->builtin($e, $query) : $this->rest($e, $query, $limit);
            $this->health->succeeded('search', $e);
            $this->health->used('search', $e);

            return $out;
        } catch (DeepSeekException $ex) {
            $this->health->failed('search', $e, $ex->getMessage(), true, FailoverPolicy::classify($ex, $e->provider)['code']);
            throw $ex;
        }
    }

    private function rest(Endpoint $e, string $query, int $limit): array
    {
        $conn = $this->registry->connection($e);
        $path = trim((string) config('ai_models.research.search_path', 'tools/search'), '/');
        try {
            $res = Http::withToken($conn['api_key'])
                ->timeout(max(5, (int) config('ai_models.research.timeout', 30)))
                ->connectTimeout($conn['connect_timeout'])
                ->acceptJson()
                ->post($conn['base'].'/'.$path, ['text_query' => $query, 'limit' => max(1, min(20, $limit))]);
        } catch (\Throwable $ex) {
            throw DeepSeekException::transport($ex->getMessage());
        }
        if (! $res->successful()) {
            throw DeepSeekException::http($res->status(), mb_substr((string) $res->body(), 0, 500));
        }
        $results = [];
        foreach ((array) ($res->json('search_results') ?? []) as $it) {
            if (! is_array($it)) {
                continue;
            }
            $url = (string) ($it['url'] ?? $it['link'] ?? '');
            if (! preg_match('#^https?://#i', $url)) {
                continue;
            }
            $snippet = (string) ($it['snippet'] ?? '');
            if ($snippet === '' && is_array($it['chunks'] ?? null)) {
                $snippet = implode(' ', array_map(static fn ($c): string => is_array($c) ? (string) ($c['text'] ?? '') : '', array_slice($it['chunks'], 0, 2)));
            }
            $results[] = [
                'title' => mb_substr((string) ($it['title'] ?? $url), 0, 200),
                'url' => mb_substr($url, 0, 1000),
                'snippet' => mb_substr($snippet, 0, 1200),
                'site_name' => isset($it['site_name']) ? mb_substr((string) $it['site_name'], 0, 100) : null,
                'date' => isset($it['date']) ? mb_substr((string) $it['date'], 0, 40) : null,
            ];
            if (count($results) >= $limit) {
                break;
            }
        }

        return ['results' => $results, 'endpoint' => $e->id, 'answer' => null];
    }

    private function builtin(Endpoint $e, string $query): array
    {
        $client = $this->registry->client($e);
        $tools = [['type' => 'builtin_function', 'function' => ['name' => '$web_search']]];
        $messages = [
            ['role' => 'system', 'content' => '你是行业调研助手。先联网搜索，再用中文给出要点，每条要点后面用 Markdown 链接注明来源网址。'],
            ['role' => 'user', 'content' => $query],
        ];
        for ($round = 0; $round < 3; $round++) {
            $r = $client->chat($messages, ['tools' => $tools, 'effort' => '', 'max_tokens' => 4096]);
            if (! $r->hasToolCalls()) {
                return ['results' => self::linksFrom($r->content), 'endpoint' => $e->id, 'answer' => $r->content];
            }
            $messages[] = $r->toAssistantMessage();
            foreach ($r->toolCalls as $call) {
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($call['id'] ?? ''),
                    'name' => (string) ($call['function']['name'] ?? '$web_search'),
                    // $web_search：把模型给的 arguments 原样交回，搜索由 Kimi 服务端执行
                    'content' => (string) ($call['function']['arguments'] ?? '{}'),
                ];
            }
        }
        throw new DeepSeekException('联网搜索回合过多，已停止。');
    }

    /** @return list<array{title: string, url: string, snippet: string, site_name: ?string, date: ?string}> */
    public static function linksFrom(string $text): array
    {
        $out = [];
        $seen = [];
        if (preg_match_all('/\[([^\]]{1,200})\]\((https?:\/\/[^\s)]+)\)/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                if (! isset($seen[$hit[2]])) {
                    $seen[$hit[2]] = true;
                    $out[] = ['title' => $hit[1], 'url' => $hit[2], 'snippet' => '', 'site_name' => null, 'date' => null];
                }
            }
        }
        if (preg_match_all('#https?://[^\s)\]>"]+#u', $text, $m2)) {
            foreach ($m2[0] as $url) {
                if (! isset($seen[$url])) {
                    $seen[$url] = true;
                    $out[] = ['title' => $url, 'url' => $url, 'snippet' => '', 'site_name' => null, 'date' => null];
                }
            }
        }

        return array_slice($out, 0, 12);
    }
}
