<?php

namespace App\SiteAi\Http;

use App\SiteAi\Billing\PointsLedger;
use App\SiteAi\Billing\QuotaDenied;
use App\SiteAi\Catalog\SectionCatalog;
use App\SiteAi\Draft\DraftInput;
use App\SiteAi\Draft\DraftService;
use App\SiteAi\Draft\DraftStore;
use App\SiteAi\Draft\IndustryLibrary;
use App\SiteAi\Draft\Prompt;
use App\SiteAi\Llm\ModelClient;
use App\SiteAi\Reference\ReferenceRejected;
use App\SiteAi\Reference\UrlGuard;
use App\SiteAi\Rewrite\RewriteFailed;
use App\SiteAi\Rewrite\RewriteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * 企业端 /api/v1/website/ai/*（S4）。企业、用户来自 S1 的 site.tenant 中间件（$request->attributes company_id / user_id）。
 * 回包 {code, message, data}（S1-接口 §1.3）。
 */
class SiteAiController extends Controller
{
    public function __construct(
        private readonly IndustryLibrary $industries,
        private readonly SectionCatalog $catalog,
        private readonly PointsLedger $points,
        private readonly ModelClient $llm,
    ) {}

    private static function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status);
    }

    private static function fail(int $status, string $code, string $message, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status);
    }

    /** @return array{0: int, 1: int}|JsonResponse */
    private function who(Request $request): array|JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return self::fail(401, 'MISSING_AUTH_CONTEXT', '缺少企业和用户信息');
        }

        return [$companyId, $userId];
    }

    private function gate(Request $request, string $bucket): ?JsonResponse
    {
        if (! config('site_ai.enabled')) {
            return self::fail(503, 'SITE_AI_DISABLED', 'AI 起稿与改写暂不可用（平台已关闭），可以先手动编辑官网');
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        $max = (int) config('site_ai.rate.'.$bucket.'_per_minute', 10);
        if ($max > 0 && ! RateLimiter::attempt('site_ai:'.$bucket.':'.$companyId, $max, fn () => true, 60)) {
            return self::fail(429, 'SITE_AI_RATE_LIMITED', '操作太频繁，请一分钟后再试');
        }

        return null;
    }

    /** 向导需要的选项：行业、栏目、风格、主题、价格、模型是否就绪 */
    public function options(Request $request): JsonResponse
    {
        $who = $this->who($request);
        if ($who instanceof JsonResponse) {
            return $who;
        }
        $themes = [];
        foreach ((array) config('site_ai.themes', []) as $k => $t) {
            $themes[] = ['key' => $k, 'name' => $t['name'], 'primary' => $t['primary'], 'accent' => $t['accent']];
        }

        return self::ok([
            'enabled' => (bool) config('site_ai.enabled'),
            'model_ready' => $this->llm->available(),
            'industries' => $this->industries->options(),
            'columns' => array_map(fn ($k, $c) => ['key' => $k, 'label' => $c['label']], array_keys(IndustryLibrary::COLUMNS), IndustryLibrary::COLUMNS),
            'styles' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v], array_keys(Prompt::STYLES), Prompt::STYLES),
            'rewrite_modes' => array_map(fn ($k, $v) => ['key' => $k, 'label' => explode('：', $v)[0]], array_keys(Prompt::REWRITE_MODES), Prompt::REWRITE_MODES),
            'themes' => $themes,
            'points' => ['draft' => $this->points->cost('draft'), 'rewrite' => $this->points->cost('rewrite'), 'seo' => $this->points->cost('seo')],
            'reference_enabled' => (bool) config('site_ai.reference.enabled', true),
        ]);
    }

    /** 开始起稿：回 draft_id，前端轮询 GET drafts/{id}（site_ai.async = false 时同步跑完直接回结果） */
    public function startDraft(Request $request, DraftStore $store, DraftService $service, UrlGuard $guard): JsonResponse
    {
        $who = $this->who($request);
        if ($who instanceof JsonResponse) {
            return $who;
        }
        [$companyId, $userId] = $who;
        if ($resp = $this->gate($request, 'draft')) {
            return $resp;
        }
        try {
            $input = DraftInput::normalize((array) $request->json()->all() ?: $request->all(), $this->industries);
        } catch (ValidationException $e) {
            return self::fail(422, 'SITE_AI_INVALID_INPUT', '请检查：'.implode('、', array_keys($e->errors())), ['errors' => $e->errors()]);
        }
        // 参考网址先过 SSRF 闸（不发请求，只看地址和解析结果）：不合规直接告诉客户
        if ($input['reference_url'] !== '') {
            if (! config('site_ai.reference.enabled', true)) {
                $input['reference_url'] = '';
            } else {
                try {
                    $guard->check($input['reference_url']);
                } catch (ReferenceRejected $e) {
                    return self::fail(422, 'SITE_AI_REFERENCE_REJECTED', '参考网址不能用：'.$e->getMessage());
                }
            }
        }
        try {
            $this->points->assertAvailable($companyId, 'draft');
        } catch (QuotaDenied $e) {
            return self::fail(402, 'QUOTA_EXCEEDED', $e->getMessage(), $e->data);
        }
        $lock = Cache::lock('site_ai:draft-lock:'.$companyId, (int) config('site_ai.draft_lock', 300));
        if (! $lock->get()) {
            return self::fail(409, 'SITE_AI_BUSY', '上一次起稿还在进行中，请稍等');
        }
        $owner = $lock->owner();
        $state = $store->create($companyId, $userId, $input['reference_url'] !== '');

        if (! config('site_ai.async', true)) {
            $state = $service->run($input, $state, $owner);

            return self::ok(DraftStore::present($state));
        }
        // 先回 draft_id，响应发出去以后（fastcgi_finish_request 之后）再跑
        app()->terminating(function () use ($service, $input, $state, $owner): void {
            @set_time_limit((int) config('site_ai.http.draft_timeout', 180) * 3 + 60);
            $service->run($input, $state, $owner);
        });

        return self::ok(DraftStore::present($state), 202);
    }

    public function showDraft(Request $request, DraftStore $store, string $id): JsonResponse
    {
        $who = $this->who($request);
        if ($who instanceof JsonResponse) {
            return $who;
        }
        $state = $store->get($who[0], $id);
        if ($state === null) {
            return self::fail(404, 'SITE_AI_DRAFT_NOT_FOUND', '起稿结果已过期或不存在，请重新生成');
        }

        return self::ok(DraftStore::present($state));
    }

    /** 最近一次起稿（还在跑 / 已出结果，缓存期内）；没有回 404 */
    public function latestDraft(Request $request, DraftStore $store): JsonResponse
    {
        $who = $this->who($request);
        if ($who instanceof JsonResponse) {
            return $who;
        }
        $state = $store->latest($who[0]);
        if ($state === null) {
            return self::fail(404, 'SITE_AI_DRAFT_NOT_FOUND', '没有进行中或可恢复的起稿');
        }

        return self::ok(DraftStore::present($state));
    }

    /** 区块 AI 改写 */
    public function rewrite(Request $request, RewriteService $service): JsonResponse
    {
        $who = $this->who($request);
        if ($who instanceof JsonResponse) {
            return $who;
        }
        if ($resp = $this->gate($request, 'small')) {
            return $resp;
        }
        $v = Validator::make($request->all(), [
            'type' => ['required', 'string', 'max:40'],
            'props' => ['present', 'array'],
            'mode' => ['required', 'string', 'in:'.implode(',', array_keys(Prompt::REWRITE_MODES))],
            'instruction' => ['nullable', 'string', 'max:200', 'required_if:mode,custom'],
            'context' => ['nullable', 'array'],
            'context.company' => ['nullable', 'string', 'max:40'],
            'context.industry' => ['nullable', 'string', 'max:40'],
            'context.business' => ['nullable', 'string', 'max:500'],
        ]);
        if ($v->fails()) {
            return self::fail(422, 'SITE_AI_INVALID_INPUT', '请检查：'.implode('、', array_keys($v->errors()->toArray())), ['errors' => $v->errors()->toArray()]);
        }
        $d = $v->validated();
        if (strlen((string) json_encode($d['props'])) > 64 * 1024) {
            return self::fail(422, 'SITE_AI_INVALID_INPUT', '区块参数太大');
        }
        try {
            $res = $service->rewrite($who[0], $who[1], (string) $d['type'], (array) $d['props'], (string) $d['mode'], trim((string) ($d['instruction'] ?? '')), (array) ($d['context'] ?? []));
        } catch (QuotaDenied $e) {
            return self::fail(402, 'QUOTA_EXCEEDED', $e->getMessage(), $e->data);
        } catch (RewriteFailed $e) {
            return self::fail($e->status, $e->errorCode, $e->getMessage());
        }

        // points_used：S3 编辑器（ai-rewrite.vue）认这个名字
        return self::ok($res + ['points_used' => $res['points']]);
    }

    /** SEO 生成（标题、关键词、描述） */
    public function seo(Request $request, RewriteService $service): JsonResponse
    {
        $who = $this->who($request);
        if ($who instanceof JsonResponse) {
            return $who;
        }
        if ($resp = $this->gate($request, 'small')) {
            return $resp;
        }
        $v = Validator::make($request->all(), [
            'config' => ['required', 'array'],
            'page' => ['nullable', 'string', 'max:32', 'regex:/^[a-z][a-z0-9-]{0,31}$/'],
            'context' => ['nullable', 'array'],
            'context.company' => ['nullable', 'string', 'max:40'],
            'context.city' => ['nullable', 'string', 'max:20'],
            'context.business' => ['nullable', 'string', 'max:500'],
        ]);
        if ($v->fails()) {
            return self::fail(422, 'SITE_AI_INVALID_INPUT', '请检查：'.implode('、', array_keys($v->errors()->toArray())), ['errors' => $v->errors()->toArray()]);
        }
        $d = $v->validated();
        if (strlen((string) json_encode($d['config'])) > 512 * 1024) {
            return self::fail(422, 'SITE_AI_INVALID_INPUT', '配置太大');
        }
        try {
            $res = $service->seo($who[0], $who[1], (array) $d['config'], (string) ($d['page'] ?? ''), (array) ($d['context'] ?? []));
        } catch (QuotaDenied $e) {
            return self::fail(402, 'QUOTA_EXCEEDED', $e->getMessage(), $e->data);
        } catch (RewriteFailed $e) {
            return self::fail($e->status, $e->errorCode, $e->getMessage());
        }

        return self::ok($res);
    }
}
