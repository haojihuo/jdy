<?php

namespace App\Modules\Sandbox\Services;

use App\Support\PartnerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 沙箱编排的三个出站：installer-service、company-service（沙箱企业）、billing（H8 别名 + /check）。
 * 对端业务拒绝（4xx 带 code）原样转成 PartnerException；连不上 / 5xx → UPSTREAM_UNAVAILABLE。
 * 非 final：测试里用 Http::fake 或直接 mock。
 */
class Upstreams
{
    // ---------------------------------------------------------------- installer

    /** @param array<string, mixed> $payload */
    public function createTask(string $kind, string $idempotencyKey, array $payload, int $delegationId, bool $runNow = false): array
    {
        return $this->installer('post', '/api/v1/internal/installer/tasks', [
            'kind' => $kind, 'idempotency_key' => $idempotencyKey, 'payload' => $payload, 'delegation_id' => $delegationId, 'run_now' => $runNow,
        ], $runNow ? (int) config('sandbox.snapshot_timeout') : null);
    }

    public function task(int $taskId, int $afterSeq = 0): array
    {
        return $this->installer('get', '/api/v1/internal/installer/tasks/'.$taskId.'?after_seq='.max(0, $afterSeq), []);
    }

    /** @param array<string, mixed> $body */
    public function precheck(array $body): array
    {
        return $this->installer('post', '/api/v1/internal/installer/precheck', $body, (int) config('sandbox.snapshot_timeout'));
    }

    /** 沙箱销毁后收回 installer_rw 对该沙箱库的授权（K 包；installer 调 root 授权助手 revoke，幂等） */
    public function revokeSandboxGrant(int $sandboxCompanyId): array
    {
        return $this->installer('post', '/api/v1/internal/installer/sandbox-grants/'.$sandboxCompanyId.'/revoke', []);
    }

    private function installer(string $method, string $path, array $body, ?int $timeout = null): array
    {
        $token = (string) config('sandbox.installer_token');
        if ($token === '') {
            throw PartnerException::upstream('installer', '安装器口令没有配置');
        }

        return $this->call('installer', fn () => Http::withHeaders(['X-Installer-Internal-Token' => $token, 'X-Service-Name' => 'partner-service'])
            ->acceptJson()->timeout($timeout ?? (int) config('sandbox.installer_timeout'))
            ->{$method}(config('sandbox.installer_url').$path, $method === 'get' ? null : $body));
    }

    // ---------------------------------------------------------------- company-service

    public function createSandboxCompany(int $originCompanyId, int $delegationId, string $delegationNo): array
    {
        return $this->company('post', '/api/v1/internal/jdy2/sandbox-companies', ['origin_company_id' => $originCompanyId, 'delegation_id' => $delegationId, 'delegation_no' => $delegationNo]);
    }

    public function destroySandboxCompany(int $sandboxCompanyId): array
    {
        return $this->company('delete', '/api/v1/internal/jdy2/sandbox-companies/'.$sandboxCompanyId, []);
    }

    // ---------------------------------------------------------------- users-service（F 的沙箱标记：拒绝给沙箱企业建普通成员）

    public function markUsersSandbox(int $sandboxCompanyId, int $delegationId): array
    {
        return $this->company('put', '/api/v1/internal/jdy2/sandbox-companies/'.$sandboxCompanyId, ['delegation_id' => $delegationId], 'sandbox.users_url', 'users');
    }

    public function unmarkUsersSandbox(int $sandboxCompanyId): array
    {
        return $this->company('delete', '/api/v1/internal/jdy2/sandbox-companies/'.$sandboxCompanyId, [], 'sandbox.users_url', 'users');
    }

    private function company(string $method, string $path, array $body, string $urlKey = 'sandbox.company_url', string $service = 'company'): array
    {
        $token = (string) config('sandbox.internal_service_token');
        if ($token === '') {
            throw PartnerException::upstream($service, '服务间口令没有配置');
        }

        return $this->call($service, fn () => Http::withHeaders(['X-Internal-Service-Token' => $token, 'X-Service-Name' => 'partner-service'])
            ->acceptJson()->timeout((int) config('sandbox.company_timeout'))
            ->{$method}(config($urlKey).$path, $body));
    }

    // ---------------------------------------------------------------- billing（H8 + /check）

    public function putBillingAlias(int $sandboxCompanyId, int $originCompanyId, int $payerCompanyId, int $delegationId): array
    {
        return $this->billing('put', '/api/v1/internal/billing/sandbox-companies', 0, [
            'sandbox_company_id' => $sandboxCompanyId, 'origin_company_id' => $originCompanyId,
            'payer_company_id' => $payerCompanyId, 'delegation_id' => (string) $delegationId,
        ]);
    }

    public function deleteBillingAlias(int $sandboxCompanyId): array
    {
        return $this->billing('delete', '/api/v1/internal/billing/sandbox-companies/'.$sandboxCompanyId, 0, []);
    }

    /** strict=false：额度不够也返回 200 + allowed=false，由预检汇总成 quota_issues */
    public function billingCheck(int $companyId, string $meter, int $qty, ?int $current = null): array
    {
        return $this->billing('post', '/api/v1/internal/billing/check', $companyId, array_filter(['meter' => $meter, 'qty' => $qty, 'current' => $current, 'strict' => false], static fn ($v) => $v !== null));
    }

    private function billing(string $method, string $path, int $companyId, array $body): array
    {
        $token = (string) config('partner.billing.internal_token');
        if ($token === '') {
            throw PartnerException::upstream('billing', 'billing 口令没有配置');
        }

        return $this->call('billing', fn () => Http::withHeaders([
            'X-Billing-Internal-Token' => $token, 'X-Company-Id' => (string) $companyId, 'X-User-Id' => '0', 'X-Service-Name' => 'partner-service',
        ])->acceptJson()->timeout((int) config('partner.billing.timeout', 8))->{$method}(config('partner.billing.url').$path, $body));
    }

    // ----------------------------------------------------------------

    private function call(string $service, callable $fn): array
    {
        try {
            /** @var Response $r */
            $r = $fn();
        } catch (ConnectionException) {
            throw PartnerException::upstream($service);
        }
        $json = $r->json();
        if ($r->successful() && is_array($json) && ($json['code'] ?? 'OK') === 'OK') {
            return (array) ($json['data'] ?? []);
        }
        if ($r->status() >= 400 && $r->status() < 500 && is_array($json) && isset($json['code'])) {
            throw new PartnerException((string) $json['code'], (string) ($json['message'] ?? $service.' 拒绝了请求'), $r->status(), is_array($json['data'] ?? null) ? $json['data'] : null);
        }

        throw PartnerException::upstream($service);
    }
}
