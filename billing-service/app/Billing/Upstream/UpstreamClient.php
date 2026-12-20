<?php

namespace App\Billing\Upstream;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 调上游 company-service / rules-service（都只监听 127.0.0.1）。
 *
 * 口令：两个服务的 overlay 都挂了全局中间件 Jdy2InternalServiceToken，要求 X-Internal-Service-Token = INTERNAL_SERVICE_TOKEN
 * （INTERNAL_TOKEN_ENFORCE 打开之前缺口令只记告警）。本服务配了就带，没配就不带。
 *
 * 用到的上游接口（都是上游现成的，不改上游）：
 *   company-service  GET  /api/v1/companies/me/subscription              （X-Company-Id）→ is_platform
 *                    POST /api/v1/platform/customers/{id}/change-plan     改套餐（双写 companies.plan_id）
 *                    POST /api/v1/platform/customers/{id}/extend-period   同一套餐改到期
 *                    GET  /api/v1/platform/customers?plan_id=&page=&limit=  按套餐列企业（存量迁移用）
 *                    POST /api/v1/platform/customers/resolve-names        企业名称
 *   rules-service    GET  /api/v1/plans?limit=200、POST /api/v1/plans、PUT /api/v1/plans/{id}
 * 失败一律抛 RuntimeException，调用方决定是记下来重试还是忽略。
 */
class UpstreamClient
{
    private function http(): PendingRequest
    {
        $req = Http::timeout((int) config('billing.upstream_timeout', 10))->acceptJson()
            ->withHeaders(['X-Service-Name' => 'billing-service']);
        $token = (string) config('billing.internal_service_token');
        if ($token !== '') {
            $req = $req->withHeaders(['X-Internal-Service-Token' => $token]);
        }

        return $req;
    }

    private function company(string $path): string
    {
        return rtrim((string) config('billing.company_url'), '/').$path;
    }

    private function rules(string $path): string
    {
        return rtrim((string) config('billing.rules_url'), '/').$path;
    }

    /** @return array<string, mixed>|list<mixed> */
    private function json(Response $r, string $what): array
    {
        if (! $r->successful()) {
            $msg = is_array($r->json()) ? (string) ($r->json('message') ?? '') : '';
            throw new RuntimeException($what.' 失败：HTTP '.$r->status().($msg !== '' ? ' '.$msg : ''));
        }
        $body = $r->json();
        if (! is_array($body)) {
            throw new RuntimeException($what.' 返回的不是 JSON');
        }

        return $body;
    }

    public function isPlatformCompany(int $companyId): bool
    {
        return (bool) ($this->subscriptionSnapshot($companyId)['is_platform'] ?? false);
    }

    /** 企业在上游的当前套餐快照：{plan_id, plan_code, status, expires_at, is_platform, …} @return array<string, mixed> */
    public function subscriptionSnapshot(int $companyId): array
    {
        $r = $this->http()->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => '0'])
            ->get($this->company('/api/v1/companies/me/subscription'));

        return $this->json($r, '查询企业订阅快照');
    }

    /** @return list<array<string, mixed>> */
    public function listPlans(): array
    {
        $body = $this->json($this->http()->get($this->rules('/api/v1/plans'), ['limit' => 200]), '读取上游套餐');

        return array_values(array_filter($body, 'is_array'));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createPlan(array $payload): array
    {
        return $this->json($this->http()->post($this->rules('/api/v1/plans'), $payload), '新建上游套餐');
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updatePlan(int $planId, array $payload): array
    {
        return $this->json($this->http()->put($this->rules('/api/v1/plans/'.$planId), $payload), '更新上游套餐');
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function changePlan(int $companyId, array $payload): array
    {
        return $this->json($this->http()->post($this->company('/api/v1/platform/customers/'.$companyId.'/change-plan'), $payload), '上游改套餐');
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function extendPeriod(int $companyId, array $payload): array
    {
        return $this->json($this->http()->post($this->company('/api/v1/platform/customers/'.$companyId.'/extend-period'), $payload), '上游改到期');
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function listCustomers(int $planId, int $page, int $limit = 100): array
    {
        $body = $this->json($this->http()->get($this->company('/api/v1/platform/customers'), [
            'plan_id' => $planId, 'page' => $page, 'limit' => $limit,
        ]), '列上游企业');

        return ['items' => array_values(array_filter((array) ($body['items'] ?? []), 'is_array')), 'total' => (int) ($body['total'] ?? 0)];
    }

    /**
     * @param  list<int>  $companyIds
     * @return array<string, mixed>
     */
    public function resolveNames(array $companyIds, ?string $keyword = null): array
    {
        $payload = ['company_ids' => array_values($companyIds)];
        if ($keyword !== null && $keyword !== '') {
            $payload['keyword'] = $keyword;
        }

        return $this->json($this->http()->post($this->company('/api/v1/platform/customers/resolve-names'), $payload), '查企业名称');
    }
}
