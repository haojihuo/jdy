<?php

namespace App\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 页面助手和平台 ai-service 打交道的三件事：开工前查额度、每次模型请求记点数、查企业的「外部 AI 授权」。
 * 做法照写死系统的 app\Billing（它是只读参考，没有依赖它的代码）：
 *   - 额度：GET /api/v1/ai/internal/usage?scenes=1（内部口令 + 企业号）。问不到时放行（记日志），不因为 ai-service 一时不通把人拦在外面。
 *   - 记点数：POST /api/v1/ai/internal/usage。记不上只记日志，不影响助手干活。
 *   - 授权：GET /api/v1/ai/internal/tools/consent（企业号 + 用户号 + AI 内部口令）。
 *     **问不到按没授权算**（宁可不给模型看数据）。
 */
final class AiService
{
    /** 各厂商在「外部 AI 授权」服务商名单里的名字。Kimi、千问现在不在名单的可选项里：企业只勾了个别服务商时等于没授权给它们 */
    private const PROVIDER_KEYS = ['kimi' => ['kimi', 'moonshot'], 'qwen' => ['qwen', 'dashscope'], 'zhipu' => ['zhipu']];

    private function token(): string
    {
        return (string) config('assistant.ai_internal_token');
    }

    private function base(): string
    {
        return (string) config('assistant.ai_service_url');
    }

    private function billingOn(): bool
    {
        return (bool) config('assistant.billing.enabled') && $this->token() !== '';
    }

    /**
     * 开工前看额度够不够。
     *
     * @throws QuotaDenied
     */
    public function assertAvailable(int $companyId): void
    {
        if (! $this->billingOn() || ! config('assistant.billing.enforce')) {
            return;
        }
        $summary = $this->summary($companyId);
        if ($summary === null || empty($summary['enforced'])) {
            return;
        }
        $limit = (float) ($summary['limit'] ?? 0);
        $remaining = (float) ($summary['remaining'] ?? 0);
        $need = max(1.0, (float) config('assistant.billing.min_points'));
        if ($limit > 0 && $remaining > 0 && $remaining >= (float) config('assistant.billing.min_points')) {
            return;
        }
        // 契约 §5.1：只用 402 QUOTA_EXCEEDED（以前的 AI_NOT_IN_PLAN 403 / AI_QUOTA_EXCEEDED 409 前端统一对话框认不出，409 还和并发上限撞码）
        $meter = is_array($summary['meter'] ?? null) ? $summary['meter'] : [];
        $data = [
            'meter' => 'ai_points',
            'name' => (string) ($meter['name'] ?? '算力点'),
            'limit' => $limit,
            'used' => round((float) ($summary['used'] ?? 0), 2),
            'need' => $need,
            'unit' => (string) ($meter['unit'] ?? '点'),
            'can_overage' => false,
            'upgrade_to' => $meter['upgrade_to'] ?? null,
        ];
        $message = $limit <= 0
            ? '当前套餐不含算力点额度，页面助手用不了。'
            : '本月算力点不够了（剩 '.round(max(0.0, $remaining), 1).' 点），页面助手先用不了。';

        throw new QuotaDenied('QUOTA_EXCEEDED', $message, 402, $data);
    }

    /** @return array<string, mixed>|null */
    public function summary(int $companyId): ?array
    {
        if ($this->token() === '') {
            return null;
        }
        try {
            $r = Http::timeout((int) config('assistant.billing.timeout'))->acceptJson()
                ->withHeaders(['X-Ai-Internal-Token' => $this->token(), 'X-Company-Id' => (string) $companyId])
                ->get($this->base().'/api/v1/ai/internal/usage', ['scenes' => 1]);
            if (! $r->successful()) {
                Log::warning('页面助手：查 AI 额度没成', ['company_id' => $companyId, 'status' => $r->status()]);

                return null;
            }
            $data = $r->json('data');

            return is_array($data) ? $data : null;
        } catch (Throwable $e) {
            Log::warning('页面助手：查 AI 额度出错', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /**
     * 记一次模型请求的用量。回记了多少点；没记上回 null。
     *
     * @param  array{prompt_tokens: int, completion_tokens: int, cached_tokens: int}  $usage
     */
    public function report(int $companyId, int $userId, int $pageId, string $model, array $usage, ?array $delegate = null): ?float
    {
        if (! $this->billingOn()) {
            return null;
        }
        // 委托归属（AIK）：ai-service 的 /internal/usage 在请求里按入站 X-Delegate-* 头（DelegateAttribution）交给 billing
        $headers = ['X-Ai-Internal-Token' => $this->token()];
        $delegate = \App\Support\Billing\BillingClient::delegate($delegate);
        if ($delegate !== null) {
            $headers['X-Delegate-Id'] = (string) $delegate['delegate_id'];
            if ($delegate['payer_company_id'] > 0) {
                $headers['X-Delegate-Payer-Company-Id'] = (string) $delegate['payer_company_id'];
            }
        }
        try {
            $r = Http::timeout((int) config('assistant.billing.timeout'))->acceptJson()
                ->withHeaders($headers)
                ->post($this->base().'/api/v1/ai/internal/usage', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'scene' => (string) config('assistant.billing.scene'),
                    'ref_type' => 'pg_page',
                    'ref_id' => $pageId,
                    'model' => $model,
                    'prompt_tokens' => (int) $usage['prompt_tokens'],
                    'completion_tokens' => (int) $usage['completion_tokens'],
                    'cache_hit_tokens' => (int) $usage['cached_tokens'],
                    'at' => now()->toIso8601String(),
                ]);
            if (! $r->successful()) {
                Log::warning('页面助手：记点数没成', ['company_id' => $companyId, 'page_id' => $pageId, 'model' => $model, 'status' => $r->status()]);

                return null;
            }
            $points = $r->json('data.points');

            return is_numeric($points) ? (float) $points : 0.0;
        } catch (Throwable $e) {
            Log::warning('页面助手：记点数出错', ['company_id' => $companyId, 'page_id' => $pageId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /**
     * 这家企业让不让把它的数据（样例行、带真数据的截图）发给外部模型。
     * $provider 给了就连服务商名单一起看（名单空 = 不限）。
     */
    public function dataAllowed(int $companyId, int $userId, ?string $provider = null): bool
    {
        $consent = Cache::remember("pg:consent:{$companyId}", (int) config('assistant.consent_cache_seconds'), function () use ($companyId, $userId): array {
            try {
                $r = Http::timeout(5)->acceptJson()
                    ->withHeaders([
                        'X-Ai-Internal-Token' => (string) config('assistant.ai_internal_token'),
                        'X-Service-Name' => 'page-service',
                        'X-Company-Id' => (string) $companyId,
                        'X-User-Id' => (string) $userId,
                    ])
                    ->get($this->base().'/api/v1/ai/internal/tools/consent'); // 内部接口：业务接口只认网关口令（S19 M2）
                $data = $r->successful() ? $r->json('data') : null;
                if (! is_array($data)) {
                    Log::warning('页面助手：查外部 AI 授权没成，按没授权算', ['company_id' => $companyId, 'status' => $r->status()]);

                    return ['allow' => false, 'providers' => []];
                }

                return [
                    'allow' => ($data['allow_external_ai'] ?? false) === true,
                    'providers' => array_values(array_filter((array) ($data['providers'] ?? []), 'is_string')),
                ];
            } catch (Throwable $e) {
                Log::warning('页面助手：查外部 AI 授权出错，按没授权算', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

                return ['allow' => false, 'providers' => []];
            }
        });

        if (! $consent['allow']) {
            return false;
        }
        if ($provider === null || $consent['providers'] === []) {
            return true;
        }

        return array_intersect(self::PROVIDER_KEYS[$provider] ?? [$provider], $consent['providers']) !== [];
    }
}
