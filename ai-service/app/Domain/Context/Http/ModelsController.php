<?php

namespace App\Domain\Context\Http;

use App\Http\Controllers\Controller;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Billing\UsageContext;
use App\Infrastructure\Llm\Endpoint;
use App\Infrastructure\Llm\FailoverPolicy;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelHealth;
use App\Infrastructure\Llm\ModelRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 平台端「AI 模型主备」（契约 17 · A1）：看每个用途的主备状态、手动切换、探测。只有平台企业的超管能用。
 * 只报「配没配」，绝不下发密钥或其片段。
 */
class ModelsController extends Controller
{
    private const LABELS = [
        'chat' => '生成主链路',
        'fast' => '轻量判断',
        'vision' => '看图',
        'file' => '文档解析',
        'search' => '联网搜索',
        'agent' => 'AI 问数',
        'guide' => '平台教程问答',
    ];

    public function __construct(
        private readonly ModelGateway $gateway,
        private readonly ModelRegistry $registry,
        private readonly ModelHealth $health,
    ) {}

    public function status(Request $request): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->forbidden();
        }
        $out = [];
        foreach (ModelRegistry::PURPOSES as $purpose) {
            $out[] = $this->purposeStatus($purpose);
        }

        return response()->json(['data' => [
            'purposes' => $out,
            'breaker' => (array) config('ai_models.breaker', []),
            'kimi_configured' => trim((string) config('ai_models.providers.kimi.api_key', '')) !== '',
            // 缺省主模型（jdy2.conf 的 JDY2_AI_PRIMARY → .env 的 AI_MODELS_PRIMARY）：deepseek = 首次部署安全阀，Kimi 只当备用
            'primary' => (string) config('ai_models.primary', 'deepseek'),
            'legacy_provider' => (string) config('deepseek.provider', 'deepseek'),
        ]]);
    }

    /** PUT models/{purpose}/pin {endpoint: "kimi:..." | "legacy" | null}；null = 交还自动 */
    public function pin(Request $request, string $purpose): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->forbidden();
        }
        if (! in_array($purpose, ModelRegistry::PURPOSES, true)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => '没有这个用途。'], 404);
        }
        $data = $request->validate(['endpoint' => ['present', 'nullable', 'string', 'max:120']]);
        $endpoint = $data['endpoint'] ?? null;
        if ($endpoint !== null) {
            $ids = array_map(static fn (Endpoint $e): string => $e->id, $this->registry->chain($purpose));
            if (! in_array($endpoint, $ids, true)) {
                return response()->json(['code' => 'ENDPOINT_UNAVAILABLE', 'message' => '这个模型没有在该用途里配置，或还没配密钥。'], 422);
            }
        } else {
            // 交还自动时顺手清掉主模型的熔断，让下一次调用先试主模型
            $primary = $this->registry->chain($purpose)[0] ?? null;
            if ($primary !== null) {
                $this->health->reset($purpose, $primary);
            }
        }
        $this->health->pin($purpose, $endpoint, (int) $request->headers->get('X-User-Id', 0) ?: null);

        return response()->json(['data' => $this->purposeStatus($purpose)]);
    }

    /**
     * POST models/{purpose}/probe {endpoint?}：对这个用途的一个端点发一次极小的真实调用（与生成链路同样的参数：JSON 模式、思考力度、输出上限）。
     * 点数记到平台企业（就是发起探测的平台超管所在企业），不判额（额度不够也要能探）。
     */
    public function probe(Request $request, string $purpose): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->forbidden();
        }
        if (! in_array($purpose, ['chat', 'fast', 'vision', 'agent'], true)) {
            return response()->json(['code' => 'PROBE_UNSUPPORTED', 'message' => '这个用途不支持探测（文档解析 / 联网搜索按次计费）。'], 422);
        }
        $want = (string) $request->input('endpoint', '');
        $chain = $this->registry->chain($purpose);
        $target = null;
        foreach ($chain as $e) {
            if ($want === '' || $e->id === $want) {
                $target = $e;
                break;
            }
        }
        if ($target === null) {
            return response()->json(['code' => 'ENDPOINT_UNAVAILABLE', 'message' => '没有可探测的模型。'], 422);
        }
        $out = $this->runProbe($request, $target, [$purpose]);

        return response()->json(['data' => $out + ['status_after' => $this->purposeStatus($purpose)]]);
    }

    /**
     * POST models/probe-providers：把 chat / fast / vision / agent 里配了密钥的端点（每个提供方 + 型号一个）各探一次（XA · RA P1-2）。
     * 首次部署是 DeepSeek 主、Kimi 备；这里 Kimi 全部通过后，再把 jdy2.conf 的 JDY2_AI_PRIMARY 改成 kimi 重跑 08（或在本页「固定用 Kimi」）。
     */
    public function probeProviders(Request $request): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->forbidden();
        }
        $targets = [];
        foreach (['chat', 'fast', 'vision', 'agent'] as $purpose) {
            foreach ($this->registry->chain($purpose) as $e) {
                if (! $this->registry->hasKey($e)) {
                    continue;
                }
                $targets[$e->id]['endpoint'] ??= $e;
                $targets[$e->id]['purposes'][] = $purpose;
            }
        }
        $results = [];
        foreach ($targets as $t) {
            $results[] = $this->runProbe($request, $t['endpoint'], $t['purposes']);
        }
        $kimi = array_values(array_filter($results, static fn (array $r): bool => $r['provider'] === 'kimi'));

        return response()->json(['data' => [
            'results' => $results,
            'primary' => (string) config('ai_models.primary', 'deepseek'),
            'kimi_ready' => $kimi !== [] && array_filter($kimi, static fn (array $r): bool => ! $r['ok']) === [],
        ]]);
    }

    /**
     * 一次极小的真实调用。成功 / 失败都写进各用途的主备状态（按备用记，不触发熔断）。
     *
     * @param  list<string>  $purposes
     * @return array<string, mixed>
     */
    private function runProbe(Request $request, Endpoint $target, array $purposes): array
    {
        $usage = app(UsageContext::class);
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        // 记到平台企业（场景「其它」、关联 ai_model_probe）；不判额：平台自己的连通性检查不能被额度挡住
        $usage->set($companyId, $userId > 0 ? $userId : null, UsageContext::SCENE_OTHER, 'ai_model_probe', null);
        $usage->admit();
        $provider = $target->isLegacy() ? (string) config('deepseek.provider', 'deepseek') : $target->provider;
        $label = $target->isLegacy() ? (string) config('deepseek.label', 'DeepSeek').'（原配置）' : $target->label;
        $base = ['endpoint' => $target->id, 'provider' => $provider, 'label' => $label, 'purposes' => $purposes];
        $started = microtime(true);
        try {
            $client = $this->registry->client($target);
            $r = $client->chatJson([
                ['role' => 'system', 'content' => '你是连通性检查。只输出 JSON。'],
                ['role' => 'user', 'content' => '只输出 {"ok":true}'],
            ], ['max_tokens' => max(64, (int) config('ai_models.probe.max_tokens', 512))]);
            foreach ($purposes as $p) {
                $this->health->succeeded($p, $target);
            }
            $json = json_decode(trim((string) $r->content), true);

            return $base + [
                'ok' => true,
                'model' => $r->model,
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'json_ok' => is_array($json),
                'note' => is_array($json) ? null : '通了，但回复不是纯 JSON（JSON 模式可能没生效；生成链路会自动修复，若频繁出错可设 KIMI_JSON_MODE=false）。',
            ];
        } catch (DeepSeekException $e) {
            $why = FailoverPolicy::classify($e, $provider);
            foreach ($purposes as $p) {
                $this->health->failed($p, $target, $e->getMessage(), false, $why['code']);
            }

            return $base + [
                'ok' => false,
                'error' => ModelHealth::scrub($e->getMessage()),
                'status' => $e->httpStatus,
                'reason' => $why['code'],
                'reason_text' => $why['text'],
                'ms' => (int) round((microtime(true) - $started) * 1000),
            ];
        } finally {
            $usage->clear();
        }
    }

    private function purposeStatus(string $purpose): array
    {
        $declared = $this->registry->declared($purpose);
        $usable = array_map(static fn (Endpoint $e): string => $e->id, $this->registry->chain($purpose));
        $order = $this->health->order($purpose, $this->registry->chain($purpose));
        $active = $order[0] ?? null;
        $endpoints = [];
        foreach ($declared as $i => $e) {
            $configured = in_array($e->id, $usable, true) && $this->registry->hasKey($e);
            $model = $e->model;
            if ($e->isLegacy()) {
                try {
                    $model = $this->registry->legacy()->defaultModel();
                } catch (\Throwable) {
                }
            }
            $fail = $this->health->lastFailure($purpose, $e);
            $endpoints[] = [
                'id' => $e->id,
                'provider' => $e->isLegacy() ? (string) config('deepseek.provider', 'deepseek') : $e->provider,
                'label' => $e->isLegacy() ? (string) config('deepseek.label', 'DeepSeek').'（原配置）' : $e->label,
                'model' => $model,
                'role' => $i === 0 ? 'primary' : 'backup',
                'configured' => $configured,
                'active' => $active !== null && $active->id === $e->id,
                'resting_until' => $this->health->restUntil($purpose, $e),
                'recent_failures' => $this->health->recentFailures($purpose, $e),
                'last_success_at' => $this->health->lastSuccessAt($purpose, $e),
                'last_failure' => $fail,
            ];
        }

        return [
            'purpose' => $purpose,
            'label' => self::LABELS[$purpose] ?? $purpose,
            'pinned' => $this->health->pinned($purpose),
            'active' => $active?->id,
            'last_route' => $this->health->lastRoute($purpose),
            'endpoints' => $endpoints,
        ];
    }

    private function isPlatformAdmin(Request $request): bool
    {
        return (bool) $request->attributes->get('ai_is_platform', false)
            && $request->attributes->get('ai_permission_level') === 'super_admin';
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['code' => 'AI_FORBIDDEN', 'message' => '只有平台管理员可以查看和切换模型主备。'], 403);
    }
}
