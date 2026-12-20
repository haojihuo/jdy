<?php

namespace App\Modules\Delegation\Services;

use App\Support\PartnerException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 委托模块调 users / company / forms 的薄客户端（接口形状见 product/partner-handoff/F.md 的「内部接口」一节）。
 * 失败一律抛 UPSTREAM_UNAVAILABLE（调用方决定是回给前端还是记下来由定时任务重试）——尤其「吊销」绝不能静默吞掉。
 * 单测里整个类可以 mock（非 final）。
 */
class Upstream
{
    /** @param array<string, mixed> $body */
    public function putGrants(array $body): array
    {
        return $this->call('users', 'PUT', '/api/v1/internal/jdy2/delegate/grants', $body);
    }

    public function deleteGrants(int $delegationId, ?string $reason = null): array
    {
        return $this->call('users', 'DELETE', '/api/v1/internal/jdy2/delegate/grants/'.$delegationId, array_filter(['reason' => $reason]));
    }

    /** 预登记一次性进入码（只传哈希，partner-service 永远拿不到 token 明文） */
    public function registerEnterCode(int $delegationId, int $userId, string $targetKind, string $codeHash, int $ttl): array
    {
        return $this->call('users', 'POST', '/api/v1/internal/jdy2/delegate/issue-token', [
            'delegation_id' => $delegationId, 'user_id' => $userId, 'target_kind' => $targetKind, 'code_hash' => $codeHash, 'ttl_seconds' => $ttl,
        ]);
    }

    /** @param array<string, mixed> $body */
    public function putMembers(array $body): array
    {
        return $this->call('company', 'PUT', '/api/v1/internal/jdy2/delegate-members', $body);
    }

    public function deleteMembers(int $companyId, int $delegationId): array
    {
        return $this->call('company', 'DELETE', '/api/v1/internal/jdy2/delegate-members?'.http_build_query(['company_id' => $companyId, 'delegation_id' => $delegationId]), []);
    }

    /** @param array<string, mixed> $body  op = restore / revert / soft-delete */
    public function forms(string $op, array $body): array
    {
        return $this->call('forms', 'POST', '/api/v1/internal/jdy2/instances/'.$op, $body);
    }

    /** @return array<string, mixed> 下游 data */
    protected function call(string $service, string $method, string $path, array $body): array
    {
        $base = (string) config('delegation.'.$service.'_url', '');
        $headers = ['Accept' => 'application/json', 'X-Service-Name' => 'partner-service'];
        $token = (string) config('delegation.internal_service_token', '');
        if ($token !== '') {
            $headers['X-Internal-Service-Token'] = $token;
        }
        if ($service === 'forms') {
            $headers['X-Partner-Internal-Token'] = (string) config('partner.internal_token', '');
        }
        try {
            $req = Http::timeout((int) config('delegation.timeout', 8))->withHeaders($headers);
            $r = match ($method) {
                'PUT' => $req->put($base.$path, $body),
                'DELETE' => $req->delete($base.$path, $body),
                default => $req->post($base.$path, $body),
            };
        } catch (Throwable $e) {
            Log::warning('delegation.upstream_unreachable', ['service' => $service, 'path' => $path, 'error' => $e->getMessage()]);
            throw PartnerException::upstream($service.'-service');
        }
        $json = $r->json();
        if ($r->successful() && is_array($json) && (($json['code'] ?? 'OK') === 'OK')) {
            return is_array($json['data'] ?? null) ? $json['data'] : [];
        }
        $code = is_array($json) ? (string) ($json['code'] ?? '') : '';
        Log::warning('delegation.upstream_failed', ['service' => $service, 'path' => $path, 'status' => $r->status(), 'code' => $code]);
        if ($r->status() >= 400 && $r->status() < 500 && $code !== '') {
            // 业务拒绝（例如 MEMBER_ALREADY_IN_COMPANY、GRANT_NOT_FOUND）原样带给调用方
            throw new PartnerException($code, (string) ($json['message'] ?? '下游拒绝了请求'), $r->status() === 404 ? 409 : $r->status(), is_array($json['data'] ?? null) ? $json['data'] : null);
        }
        throw PartnerException::upstream($service.'-service');
    }
}
