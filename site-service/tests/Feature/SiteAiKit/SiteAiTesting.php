<?php

namespace Tests\Feature\SiteAiKit;

use App\SiteAi\Catalog\SectionCatalog;
use App\SiteAi\Draft\IndustryLibrary;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * S4 测试公用：配置、身份头、假模型（OpenAI 兼容口）、假 ai-service 额度与记账。
 * 模型调用一律走假响应（契约：测试不调真模型）。
 */
trait SiteAiTesting
{
    /** @var list<array<string, mixed>|int> 假模型依次回的东西：数组 = 函数参数，int = HTTP 错误码 */
    protected array $llmQueue = [];

    protected int $llmCalls = 0;

    protected function siteAiSetUp(): void
    {
        config([
            'site_ai.enabled' => true,
            'site_ai.async' => false,
            'site_ai.providers.deepseek.key' => 'test-llm-key',
            'site_ai.providers.deepseek.base_url' => 'https://llm.test/v1',
            'site_ai.providers.kimi.key' => '',
            'site_ai.providers.qwen.key' => '',
            'site_ai.providers.zhipu.key' => '',
            'site_ai.chain' => ['deepseek-chat'],
            'site_ai.ai_service.url' => 'http://ai.test',
            'site_ai.ai_service.token' => 'test-ai-token',
            'site_ai.ai_service.enforce' => true,
            'site_ai.rate.draft_per_minute' => 100,
            'site_ai.rate.small_per_minute' => 100,
            'site_ai.reference.enabled' => true,
        ]);
        $this->llmQueue = [];
        $this->llmCalls = 0;
    }

    /** @return array<string, string> */
    protected function aiHeaders(int $companyId = 101, int $userId = 7): array
    {
        if (method_exists($this, 'gatewayHeaders')) {
            return $this->gatewayHeaders($companyId, $userId);
        }

        return ['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId];
    }

    /**
     * @param  list<array<string, mixed>|int>  $llm
     */
    protected function fakeAi(array $llm, float $remaining = 500.0, bool $enforced = true): void
    {
        $this->llmQueue = $llm;
        Http::fake([
            'llm.test/*' => function (HttpRequest $req) {
                $this->llmCalls++;
                $next = array_shift($this->llmQueue);
                if ($next === null) {
                    return Http::response(['error' => ['message' => 'no more fake responses']], 500);
                }
                if (is_int($next)) {
                    return Http::response(['error' => ['message' => 'fake error']], $next);
                }

                return Http::response(self::toolResponse($next), 200);
            },
            'ai.test/api/v1/ai/internal/usage*' => function (HttpRequest $req) use ($remaining, $enforced) {
                if ($req->method() === 'GET') {
                    return Http::response(['data' => ['limit' => 1000, 'used' => 1000 - $remaining, 'remaining' => $remaining, 'enforced' => $enforced, 'tokens_per_point' => 1000]]);
                }

                return Http::response(['data' => ['recorded' => true, 'id' => 1, 'points' => round(((int) $req['prompt_tokens']) / 1000, 4)]], 201);
            },
        ]);
        if (method_exists($this, 'fakePlatform')) {
            $this->fakePlatform();
        }
    }

    /** @return list<HttpRequest> 记账（POST /internal/usage）的请求 */
    protected function charges(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/internal/usage') && $r->method() === 'POST')->map(fn ($p) => $p[0])->values()->all();
    }

    /** @param array<string, mixed> $args */
    protected static function toolResponse(array $args, string $name = ''): array
    {
        return [
            'id' => 'chatcmpl-test',
            'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', 'message' => [
                'role' => 'assistant', 'content' => null,
                'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $name ?: ($args['__tool'] ?? 'submit_site_draft'), 'arguments' => json_encode(array_diff_key($args, ['__tool' => 1]), JSON_UNESCAPED_UNICODE)]]],
            ]]],
            'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 800, 'total_tokens' => 2000],
        ];
    }

    /** 向导输入 @return array<string, mixed> */
    protected function wizardInput(array $over = []): array
    {
        return $over + [
            'company' => '海川安全卫生评价有限公司',
            'industry' => 'safety',
            'business' => '职业病危害因素检测与评价、安全评价；服务化工、医药、制造业客户。',
            'city' => '天津',
            'phone' => '022-12345678',
            'style' => 'steady',
            'columns' => ['services', 'cases', 'disclosure', 'news', 'about', 'qualification', 'contact'],
        ];
    }

    /**
     * 用行业默认组合拼一份「合法的模型输出」：文案前加 AI· 以便认出来。
     *
     * @return array<string, mixed>
     */
    protected function validModelOutput(string $industry = 'safety'): array
    {
        $lib = app(IndustryLibrary::class);
        $input = \App\SiteAi\Draft\DraftInput::normalize($this->wizardInput(['industry' => $industry]), $lib);
        $c = $lib->build($input, 0);
        $catalog = app(SectionCatalog::class);
        $pages = [];
        $homeIds = [];
        foreach ($c['pages'] as $p) {
            $secs = [];
            foreach ($p['sections'] as $s) {
                if (! $catalog->has($s['type'])) {
                    continue;
                }
                if (isset($s['props']['title']) && is_string($s['props']['title'])) {
                    $s['props']['title'] = mb_substr('AI·'.$s['props']['title'], 0, 20);
                }
                $secs[] = ['id' => $s['id'], 'type' => $s['type'], 'variant' => $s['variant'], 'props' => $s['props']];
                if ($p['key'] === 'home') {
                    $homeIds[] = $s['id'];
                }
            }
            $pages[] = ['key' => $p['key'], 'title' => $p['title'], 'sections' => $secs];
        }

        return [
            'site' => ['brand' => ['name' => '海川评价'], 'nav' => $c['nav'], 'pages' => $pages, 'seo' => ['title' => 'AI·海川评价', 'keywords' => '安全评价,职业卫生', 'description' => 'AI·天津的安全评价与职业卫生技术服务机构。']],
            'plans' => [
                ['name' => '方案 A · 稳重蓝', 'theme' => 'steady-blue', 'summary' => '稳重', 'home' => array_map(fn ($id) => ['id' => $id], $homeIds)],
                ['name' => '方案 B · 科技深色', 'theme' => 'tech-dark', 'summary' => '科技', 'home' => array_map(fn ($id) => ['id' => $id], array_reverse($homeIds))],
                ['name' => '方案 C · 简约白', 'theme' => 'clean-white', 'summary' => '简约', 'home' => array_map(fn ($id) => ['id' => $id], array_slice($homeIds, 0, 3))],
            ],
        ];
    }
}
