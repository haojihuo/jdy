<?php

namespace Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 测试用的假 billing-service（契约 §5.2 的内部接口），按 Http::fake 挂在 http://billing.test 上。
 * 五个自研服务的测试各放一份同样的代码。
 *
 *  - $snapshots[企业] 权益快照；没写的企业按 FREE 版默认值
 *  - $down = true：所有接口回 503（= billing 不可用）
 *  - reserve 按「上限 − 已用 − 已预留」判够不够，不够回 402 QUOTA_EXCEEDED；同一个幂等键回同一个预留号
 *  - commit 同一个幂等键只记一次
 *  - concurrency/acquire 同一个 slot_key 重复占不算两个；满了回 409 CONCURRENCY_LIMIT
 */
class BillingFake
{
    public const URL = 'http://billing.test';

    public const TOKEN = 'test-billing-token';

    /** @var array<int, array<string, mixed>> */
    public array $snapshots = [];

    public bool $down = false;

    /** @var list<array{method: string, path: string, body: array<string, mixed>, headers: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<string, array{id: string, meter: string, qty: float, company: int}> 幂等键 → 预留 */
    public array $reservations = [];

    /** @var array<string, array<string, mixed>> 幂等键 → 提交体（只记第一次） */
    public array $commits = [];

    /** @var list<string> */
    public array $released = [];

    /** @var array<string, list<string>> "企业:计量项" → 占着的槽位 */
    public array $slots = [];

    /** @var list<array<string, mixed>> */
    public array $stock = [];

    public static function install(?self $fake = null): self
    {
        $fake ??= new self;
        config([
            'billing.enabled' => true,
            'billing.url' => self::URL,
            'billing.token' => self::TOKEN,
            'billing.cache_ttl' => 60,
            'billing.down_ttl' => 0,
        ]);
        Http::fake([self::URL.'/*' => fn (Request $request) => $fake->handle($request)]);

        return $fake;
    }

    /** @param  array<string, mixed>  $meters  计量项覆盖（key → [type, limit, used, unit]） */
    public function company(int $companyId, array $meters = [], array $features = [], array $extra = []): void
    {
        $snap = $this->snapshot($companyId);
        foreach ($meters as $key => $m) {
            $snap['meters'][$key] = $m + ($snap['meters'][$key] ?? ['type' => 'FLOW', 'used' => 0, 'unit' => '次']);
        }
        $snap['features'] = $features + $snap['features'];
        $this->snapshots[$companyId] = $extra + $snap;
    }

    /** @return list<array{method: string, path: string, body: array<string, mixed>, headers: array<string, mixed>}> */
    public function calls(string $path): array
    {
        return array_values(array_filter($this->requests, static fn (array $r): bool => $r['path'] === $path));
    }

    /** @return array<string, mixed> */
    public function snapshot(int $companyId): array
    {
        return $this->snapshots[$companyId] ?? [
            'company_id' => $companyId,
            'edition' => 'FREE',
            'status' => 'ACTIVE',
            'expires_at' => null,
            'version' => 1,
            'enforce' => true,
            'exempt' => false,
            'overage_enabled' => false,
            'meters' => [
                'ai_points' => ['type' => 'FLOW', 'limit' => 200, 'used' => 0, 'unit' => '点'],
                'ai_run_max_points' => ['type' => 'CAP', 'limit' => 50, 'used' => 0, 'unit' => '点'],
                'ai_concurrent_runs' => ['type' => 'RATE', 'limit' => 1, 'used' => 0, 'unit' => '个'],
                'ai_vision_images' => ['type' => 'FLOW', 'limit' => 20, 'used' => 0, 'unit' => '张'],
                'ocr_calls' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0, 'unit' => '次'],
                'max_cube_systems' => ['type' => 'STOCK', 'limit' => 1, 'used' => 0, 'unit' => '个'],
                'max_custom_pages' => ['type' => 'STOCK', 'limit' => 3, 'used' => 0, 'unit' => '个'],
                'page_assist_runs' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0, 'unit' => '次'],
                'screenshots' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0, 'unit' => '张'],
                'page_builds' => ['type' => 'FLOW', 'limit' => 50, 'used' => 0, 'unit' => '次'],
                'storage_mb' => ['type' => 'STOCK', 'limit' => 1024, 'used' => 0, 'unit' => 'MB'],
                'docgen_docs' => ['type' => 'FLOW', 'limit' => 20, 'used' => 0, 'unit' => '份'],
                'max_surveys' => ['type' => 'STOCK', 'limit' => 3, 'used' => 0, 'unit' => '份'],
                'survey_responses' => ['type' => 'FLOW', 'limit' => 100, 'used' => 0, 'unit' => '份'],
                'wps_sessions' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0, 'unit' => '次'],
                'wps_concurrency' => ['type' => 'RATE', 'limit' => 0, 'used' => 0, 'unit' => '个'],
            ],
            'features' => [
                'f_ai_studio' => 1, 'f_ai_insight' => 1, 'f_ai_tools' => 1, 'f_custom_page' => 1, 'f_page_assist' => 0,
                'f_docgen' => 0, 'f_weboffice' => 0, 'f_survey' => 1,
            ],
        ];
    }

    /** @return array<string, mixed> 和 billing 一样的 402 回包 */
    public function quotaBody(string $meter, float $limit, float $used, float $need): array
    {
        return ['code' => 'QUOTA_EXCEEDED', 'message' => '额度不足', 'data' => [
            'meter' => $meter, 'name' => $meter, 'limit' => $limit, 'used' => $used, 'need' => $need, 'unit' => '次', 'can_overage' => false, 'upgrade_to' => 'BASIC',
        ]];
    }

    public function handle(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $path = str_replace('/api/v1/internal/billing', '', $path);
        $body = $request->method() === 'GET' ? [] : (array) $request->data();
        $this->requests[] = ['method' => $request->method(), 'path' => preg_replace('#^/entitlements/\d+$#', '/entitlements', $path), 'body' => $body, 'headers' => $request->headers()];

        if ($this->down) {
            return Http::response(['code' => 'INTERNAL', 'message' => 'down'], 503);
        }
        if (($request->header('X-Billing-Internal-Token')[0] ?? '') !== self::TOKEN) {
            return Http::response(['code' => 'FORBIDDEN', 'message' => 'bad token'], 403);
        }
        $company = (int) ($request->header('X-Company-Id')[0] ?? 0);
        $snap = $this->snapshot($company);

        if (preg_match('#^/entitlements/(\d+)$#', $path, $m)) {
            return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $this->snapshot((int) $m[1])]);
        }

        $meter = (string) ($body['meter'] ?? '');
        $m = $snap['meters'][$meter] ?? null;
        switch ($path) {
            case '/check':
                if (str_starts_with($meter, 'f_')) {
                    return (int) ($snap['features'][$meter] ?? 0) === 1
                        ? Http::response(['code' => 'OK', 'data' => ['allowed' => true]])
                        : Http::response(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '功能没开', 'data' => ['feature' => $meter, 'name' => $meter, 'upgrade_to' => 'PRO']], 403);
                }
                $limit = (float) ($m['limit'] ?? -1);
                $current = (float) ($body['current'] ?? $m['used'] ?? 0);
                $qty = (float) ($body['qty'] ?? 1);
                $ok = $limit < 0 || (($m['type'] ?? '') === 'CAP' ? $qty <= $limit : $current + $qty <= $limit);

                return $ok ? Http::response(['code' => 'OK', 'data' => ['allowed' => true]])
                    : Http::response($this->quotaBody($meter, $limit, $current, $qty), 402);

            case '/reserve':
                $key = (string) $body['idempotency_key'];
                if (isset($this->reservations[$key])) {
                    $rid = $this->reservations[$key]['id'];
                    $done = in_array($rid, $this->released, true)
                        || in_array($rid, array_map(static fn (array $c): ?string => $c['reservation_id'] ?? null, $this->commits), true);
                    // 和 billing 一致：键对应的预留已经提交 / 释放过，再用这个键回 409，要求换新键
                    if ($done) {
                        return Http::response(['code' => 'IDEMPOTENCY_KEY_REUSED', 'message' => '幂等键已用过', 'data' => ['reservation_id' => $rid]], 409);
                    }

                    return Http::response(['code' => 'OK', 'data' => ['reservation_id' => $rid, 'granted' => $this->reservations[$key]['qty']]]);
                }
                $limit = (float) ($m['limit'] ?? -1);
                $consumed = array_values(array_filter(array_map(static fn (array $c): ?string => $c['reservation_id'] ?? null, $this->commits)));
                $held = 0.0;
                foreach ($this->reservations as $r) {
                    if ($r['company'] === $company && $r['meter'] === $meter && ! in_array($r['id'], $this->released, true) && ! in_array($r['id'], $consumed, true)) {
                        $held += $r['qty'];
                    }
                }
                $used = (float) ($m['used'] ?? 0) + $this->committed($company, $meter);
                $qty = (float) $body['qty'];
                if ($limit >= 0 && $used + $held + $qty > $limit && empty($snap['overage_enabled'])) {
                    return Http::response($this->quotaBody($meter, $limit, $used, $qty), 402);
                }
                $id = 'r'.(count($this->reservations) + 1);
                $this->reservations[$key] = ['id' => $id, 'meter' => $meter, 'qty' => $qty, 'company' => $company];

                return Http::response(['code' => 'OK', 'data' => ['reservation_id' => $id, 'granted' => $qty]]);

            case '/commit':
                $key = (string) $body['idempotency_key'];
                $this->commits[$key] ??= $body + ['company' => $company];

                return Http::response(['code' => 'OK', 'data' => ['charged_from' => ['plan' => $body['qty'], 'pack' => 0, 'gift' => 0, 'cash' => 0], 'overage_cents' => 0]]);

            case '/release':
                $this->released[] = (string) $body['reservation_id'];

                return Http::response(['code' => 'OK', 'data' => []]);

            case '/concurrency/acquire':
                $k = $company.':'.$meter;
                $this->slots[$k] ??= [];
                $slot = (string) $body['slot_key'];
                if (in_array($slot, $this->slots[$k], true)) {
                    return Http::response(['code' => 'OK', 'data' => ['acquired' => true]]);
                }
                $limit = (float) ($m['limit'] ?? -1);
                if ($limit >= 0 && count($this->slots[$k]) >= $limit) {
                    return Http::response(['code' => 'CONCURRENCY_LIMIT', 'message' => '并发上限', 'data' => ['meter' => $meter, 'limit' => $limit]], 409);
                }
                $this->slots[$k][] = $slot;

                return Http::response(['code' => 'OK', 'data' => ['acquired' => true]]);

            case '/concurrency/release':
                $k = $company.':'.$meter;
                $this->slots[$k] = array_values(array_diff($this->slots[$k] ?? [], [(string) $body['slot_key']]));

                return Http::response(['code' => 'OK', 'data' => []]);

            case '/stock-report':
                $this->stock[] = $body + ['company' => $company];

                return Http::response(['code' => 'OK', 'data' => []]);
        }

        return Http::response(['code' => 'NOT_FOUND', 'message' => $path], 404);
    }

    private function committed(int $company, string $meter): float
    {
        $sum = 0.0;
        foreach ($this->commits as $c) {
            if ($c['company'] === $company && $c['meter'] === $meter) {
                $sum += (float) $c['qty'];
            }
        }

        return $sum;
    }
}
