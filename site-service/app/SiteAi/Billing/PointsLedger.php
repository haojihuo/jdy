<?php

namespace App\SiteAi\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 官网 AI 的定额扣点（H2：起稿 30 点 / 区块改写 2 点），走 ai-service 现有的点数记账。
 *
 * 选的耦合方式（与 page-service 页面助手同一条路，不改 ai-service、不直连 billing）：
 *   - 开工前：GET  {ai}/api/v1/ai/internal/usage?scenes=1（X-Ai-Internal-Token + X-Company-Id）看余额，不够回 402；问不到放行。
 *   - 成功后：POST {ai}/api/v1/ai/internal/usage 记一行账。ai-service 的 /internal/usage 只收 token 数、按
 *     「token ÷ tokens_per_point × 模型系数」折点，所以定额 N 点报成 prompt_tokens = N × tokens_per_point、
 *     model = site-ai-flat（不命中任何系数 = 1）。ai-service 落账后照旧按幂等键交给 billing（AiBilling::ledgerCreated），
 *     额度、明细、分场景统计都看得到。回来的 points 和定额对不上只记日志（说明 ai-service 的折算配置变了）。
 *   - 失败（模型不通、输出不合法退回行业默认组合）不调 record = 不扣。
 */
class PointsLedger
{
    /** 最近一次额度概览里 ai-service 报的 1 点 = 多少 token（以它为准，配置只兜底） */
    private ?int $tpp = null;

    private function token(): string
    {
        return (string) config('site_ai.ai_service.token');
    }

    private function base(): string
    {
        return (string) config('site_ai.ai_service.url');
    }

    public function cost(string $action): float
    {
        if ($this->pointsMode()) {
            $p = $this->price($action);
            if ($p !== null) {
                return (float) ($p['points'] ?? 0);
            }
        }

        return (float) config('site_ai.points.'.$action, 0);
    }

    // ------------------------------------------------------------------ 统一点数（product/44，SITE_AI_POINTS_MODE）

    /**
     * 统一点数模式：直接向 billing 按动作冻结 → 做成了结算 → 没成全退（不再事后经 ai-service 记一笔定额）。
     * 余额 0 时冻结被拒，不开工。要和 billing 的 BILLING_POINTS_MODE 一起开。
     */
    public function pointsMode(): bool
    {
        return (bool) config('site_ai.points_mode') && (string) config('billing.token') !== '' && (string) config('billing.url') !== '';
    }

    private function billingAction(string $action): string
    {
        return (string) (config('site_ai.points_actions.'.$action) ?? ('site_'.$action));
    }

    /** @return array<string, mixed>|null 价目表里这个动作的当前价（缓存 60 秒） */
    private function price(string $action): ?array
    {
        $prices = Cache::remember('site_ai:point_prices', 60, function (): array {
            $r = $this->billing('GET', '/prices', [], 0, 0);
            $out = [];
            foreach ((array) ($r['data']['prices'] ?? []) as $p) {
                if (is_array($p) && isset($p['action'])) {
                    $out[(string) $p['action']] = $p;
                }
            }

            return $out;
        });

        return $prices[$this->billingAction($action)] ?? null;
    }

    /**
     * 开工：点数模式下冻结（不够抛 QuotaDenied；billing 不通放行，返回 null）；老模式下按 $check 预检余额。
     *
     * @throws QuotaDenied
     */
    public function begin(int $companyId, int $userId, string $action, bool $check = true): ?int
    {
        if (! $this->pointsMode()) {
            if ($check) {
                $this->assertAvailable($companyId, $action);
            }

            return null;
        }
        $billingAction = $this->billingAction($action);
        $r = $this->billing('POST', '/hold', [
            'action' => $billingAction, 'units' => 1, 'idempotency_key' => 'site:'.$action.':'.$companyId.':'.Str::ulid(),
            'description' => ['draft' => '官网 AI 起稿', 'rewrite' => '官网 AI 改写一段', 'seo' => '官网 AI 生成 SEO'][$action] ?? null,
        ], $companyId, $userId);
        if ($r === null) {
            Log::warning('site-ai: 点数冻结没成（billing 不通），这次放行', ['company_id' => $companyId, 'action' => $action]);

            return null;
        }
        if (($r['status'] ?? 200) === 402 || ($r['code'] ?? 'OK') === 'QUOTA_EXCEEDED') {
            throw $this->refused($r, $action);
        }
        if (($r['code'] ?? 'OK') !== 'OK') {
            Log::warning('site-ai: 点数冻结被拒', ['company_id' => $companyId, 'action' => $action, 'code' => $r['code'] ?? null]);

            return null;
        }

        return isset($r['data']['hold_id']) ? (int) $r['data']['hold_id'] : null;
    }

    /**
     * billing 不让开工时怎么说：带了原因代号（data.reason）、或者不是点数的事，用 billing 的原话，不改也不猜；
     * 只有没带原因、确实是点数不够的老回包，才由这里说「买点数包」。回包里的字段原样带给页面，页面按 reason / can_buy 摆按钮。
     *
     * @param  array{status: int, code: string, message: string, data: mixed}  $r
     */
    private function refused(array $r, string $action): QuotaDenied
    {
        $d = is_array($r['data'] ?? null) ? $r['data'] : [];
        $data = $d + ['meter' => 'points', 'name' => '点数', 'unit' => '点', 'limit' => null, 'used' => null, 'need' => $this->cost($action), 'can_overage' => false];
        $short = $r['code'] === 'QUOTA_EXCEEDED' && (string) ($d['reason'] ?? '') === '' && $data['meter'] === 'points';
        if (! $short) {
            return new QuotaDenied($r['message'] !== '' ? $r['message'] : '这一步没有做，请稍后再试。', $data);
        }
        // need 是「已用 + 占着 + 这次」，不能当成这一步要几点；points 才是。没给还能用多少就不说
        $points = (int) ($d['points'] ?? $this->cost($action));

        return new QuotaDenied('点数不够了（'.(isset($d['available']) ? '还能用 '.(int) $d['available'].' 点，' : '').'这一步要 '.$points.' 点）。可以在费用中心买点数包。', $data);
    }

    /** 收尾：点数模式下做成了结算、没成全退；老模式下做成了按原来的定额记账 */
    public function finish(int $companyId, int $userId, string $action, ?int $holdId, bool $ok): ?float
    {
        if (! $this->pointsMode()) {
            return $ok ? $this->charge($companyId, $userId, $action) : null;
        }
        if ($holdId === null) {
            return null;
        }
        $r = $this->billing('POST', $ok ? '/settle' : '/cancel', ['hold_id' => $holdId], $companyId, $userId);
        if ($r === null || ($r['code'] ?? 'OK') !== 'OK') {
            Log::warning('site-ai: 点数'.($ok ? '结算' : '退回').'没成', ['company_id' => $companyId, 'hold_id' => $holdId, 'code' => $r['code'] ?? null]);

            return null;
        }

        return $ok ? (float) ($r['data']['charged'] ?? 0) : 0.0;
    }

    /** @return array{status: int, code: string, message: string, data: mixed}|null billing 不通 = null */
    private function billing(string $method, string $path, array $body, int $companyId, int $userId): ?array
    {
        try {
            $req = Http::timeout(max(1, (int) config('billing.timeout', 3)))->acceptJson()->withHeaders([
                'X-Billing-Internal-Token' => (string) config('billing.token'),
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) max(0, $userId),
                'X-Service-Name' => (string) config('billing.service', 'site-service'),
            ]);
            $url = rtrim((string) config('billing.url'), '/').'/api/v1/internal/billing/points'.$path;
            $r = $method === 'GET' ? $req->get($url) : $req->post($url, $body);
        } catch (Throwable $e) {
            Log::warning('site-ai: 连不上 billing', ['path' => $path, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if ($r->status() >= 500) {
            return null;
        }
        $json = $r->json();

        return ['status' => $r->status(), 'code' => (string) ($json['code'] ?? ($r->successful() ? 'OK' : 'ERROR')), 'message' => is_string($json['message'] ?? null) ? trim($json['message']) : '', 'data' => $json['data'] ?? null];
    }

    /**
     * 开工前看余额够不够 $action 的定额。
     *
     * @throws QuotaDenied
     */
    public function assertAvailable(int $companyId, string $action): void
    {
        if ($this->pointsMode()) {
            // 点数模式的预检：问 billing 这一步要多少点、够不够（真正拦人的是开工时的冻结）
            $q = $this->billing('POST', '/quote', ['action' => $this->billingAction($action), 'units' => 1], $companyId, 0);
            if ($q !== null && ($q['code'] ?? '') === 'OK' && is_array($q['data']) && empty($q['data']['enough']) && empty($q['data']['auto_topup'])) {
                throw new QuotaDenied('点数不够了（还能用 '.(int) ($q['data']['available'] ?? 0).' 点，这一步要 '.(int) ($q['data']['points'] ?? 0).' 点）。可以在费用中心买点数包。', [
                    'meter' => 'points', 'name' => '点数', 'unit' => '点', 'need' => $q['data']['points'] ?? null,
                    'available' => $q['data']['available'] ?? 0, 'can_overage' => false,
                ]);
            }

            return;
        }
        $need = $this->cost($action);
        if ($need <= 0 || $this->token() === '' || ! config('site_ai.ai_service.enforce')) {
            return;
        }
        $summary = $this->summary($companyId);
        if ($summary === null || empty($summary['enforced'])) {
            return;
        }
        $limit = (float) ($summary['limit'] ?? 0);
        $remaining = (float) ($summary['remaining'] ?? 0);
        if ($limit > 0 && $remaining >= $need) {
            return;
        }
        $meter = is_array($summary['meter'] ?? null) ? $summary['meter'] : [];

        throw new QuotaDenied($limit <= 0
            ? '当前套餐不含 AI 点数额度，官网 AI 用不了。'
            : '本月 AI 点数不够了（剩 '.round(max(0.0, $remaining), 1).' 点，这一步要 '.$need.' 点）。', [
                'meter' => 'ai_points',
                'name' => (string) ($meter['name'] ?? '算力点'),
                'limit' => $limit,
                'used' => round((float) ($summary['used'] ?? 0), 2),
                'need' => $need,
                'unit' => (string) ($meter['unit'] ?? '点'),
                'can_overage' => false,
                'upgrade_to' => $meter['upgrade_to'] ?? null,
            ]);
    }

    /** @return array<string, mixed>|null */
    public function summary(int $companyId): ?array
    {
        try {
            $r = Http::timeout((int) config('site_ai.ai_service.timeout', 5))->acceptJson()
                ->withHeaders(['X-Ai-Internal-Token' => $this->token(), 'X-Company-Id' => (string) $companyId])
                ->get($this->base().'/api/v1/ai/internal/usage', ['scenes' => 1]);
            if (! $r->successful()) {
                Log::warning('site-ai: 查 AI 额度没成', ['company_id' => $companyId, 'status' => $r->status()]);

                return null;
            }
            $data = $r->json('data');
            if (is_array($data) && (int) ($data['tokens_per_point'] ?? 0) > 0) {
                $this->tpp = (int) $data['tokens_per_point'];
            }

            return is_array($data) ? $data : null;
        } catch (Throwable $e) {
            Log::warning('site-ai: 查 AI 额度出错', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /**
     * 成功后扣定额。回记上的点数；没记上（没接 ai-service、ai-service 出错）回 null——不影响结果交付，只记日志。
     */
    public function charge(int $companyId, int $userId, string $action, int $refId = 0): ?float
    {
        $points = $this->cost($action);
        if ($points <= 0 || $this->token() === '') {
            return null;
        }
        $tpp = $this->tpp ?? (int) config('site_ai.ai_service.tokens_per_point', 1000);
        try {
            $r = Http::timeout((int) config('site_ai.ai_service.timeout', 5))->acceptJson()
                ->withHeaders(['X-Ai-Internal-Token' => $this->token()])
                ->post($this->base().'/api/v1/ai/internal/usage', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'scene' => (string) config('site_ai.ai_service.scene', 'tool'),
                    'ref_type' => 'site_ai_'.$action,
                    'ref_id' => $refId > 0 ? $refId : null,
                    'model' => (string) config('site_ai.ai_service.model_label', 'site-ai-flat'),
                    'prompt_tokens' => (int) round($points * $tpp),
                    'completion_tokens' => 0,
                    'cache_hit_tokens' => 0,
                    'at' => now()->toIso8601String(),
                ]);
            if (! $r->successful()) {
                Log::warning('site-ai: 扣点没成', ['company_id' => $companyId, 'action' => $action, 'status' => $r->status()]);

                return null;
            }
            $got = $r->json('data.points');
            $got = is_numeric($got) ? (float) $got : 0.0;
            if (abs($got - $points) > 0.01) {
                Log::warning('site-ai: ai-service 折算的点数和定额对不上（查 AI_QUOTA_TOKENS_PER_POINT / 系数配置）', ['action' => $action, 'want' => $points, 'got' => $got]);
            }

            return $got;
        } catch (Throwable $e) {
            Log::warning('site-ai: 扣点出错', ['company_id' => $companyId, 'action' => $action, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }
}
