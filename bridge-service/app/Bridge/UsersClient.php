<?php

namespace App\Bridge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * users-service（127.0.0.1:9206）内网客户端。用到的都是上游既有的服务间无鉴权路由
 * （services/users-service/routes/api.php:28-36），只有 issue-token 是 overlay 注入的。
 */
final class UsersClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $internalToken,
        private readonly int $timeout,
    ) {}

    /**
     * 按手机号查平台用户。
     *
     * @return array{id: int, mobile: ?string, wechat_bound: bool, member_status: ?string}|null
     */
    public function lookupByMobile(string $mobile, ?int $companyId = null): ?array
    {
        $query = ['mobile' => $mobile];
        if ($companyId !== null && $companyId > 0) {
            $query['company_id'] = $companyId;
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->get($this->baseUrl.'/api/v1/users/lookup', $query));
        if ($resp->status() === 404) {
            return null;
        }
        $this->assertOk($resp, '查询用户');
        $data = $resp->json();

        return is_array($data) && isset($data['id']) ? $data : null;
    }

    /**
     * 建号 + 加入企业（已存在则只确保成员关系）。
     *
     * @return array{id: int, mobile: ?string, wechat_bound: bool, member_status: string, created: bool}
     */
    public function provisionByMobile(string $mobile, int $companyId, string $displayName, ?int $operatorUserId = null): array
    {
        $body = ['mobile' => $mobile, 'company_id' => $companyId, 'display_name' => $displayName];
        if ($operatorUserId !== null && $operatorUserId > 0) {
            $body['operator_user_id'] = $operatorUserId;
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->post($this->baseUrl.'/api/v1/users/provision-by-mobile', $body));
        $this->assertOk($resp, '创建平台账号');

        return (array) $resp->json();
    }

    /**
     * @return array{user_id: int, company_id: int, member_status: string, permission_level: string}
     */
    public function ensureMembership(int $userId, int $companyId, ?string $permissionLevel = null): array
    {
        $body = ['user_id' => $userId, 'company_id' => $companyId];
        if ($permissionLevel !== null) {
            $body['permission_level'] = $permissionLevel;
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->post($this->baseUrl.'/api/v1/user-companies/ensure', $body));
        $this->assertOk($resp, '确保企业成员关系');

        return (array) $resp->json();
    }

    public function setMemberStatus(int $userId, int $companyId, string $status, ?int $operatorUserId = null): void
    {
        $body = ['user_id' => $userId, 'company_id' => $companyId, 'member_status' => $status];
        if ($operatorUserId !== null && $operatorUserId > 0) {
            $body['operator_user_id'] = $operatorUserId;
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->patch($this->baseUrl.'/api/v1/user-companies/member-status', $body));
        $this->assertOk($resp, '更新成员状态');
    }

    public function setPermissionLevel(int $userId, int $companyId, string $level): void
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->patch($this->baseUrl.'/api/v1/user-companies/permission-level', [
            'user_id' => $userId, 'company_id' => $companyId, 'permission_level' => $level,
        ]));
        $this->assertOk($resp, '更新成员身份');
    }

    /**
     * overlay 注入的 POST /api/v1/internal/bridge/issue-token：签一枚与密码登录同构的 Sanctum Token。
     *
     * @return array{token: string, expires_at: ?string, user_id: int, company_id: int}
     */
    public function issueToken(int $userId, int $companyId, string $name = 'bridge', bool $resetInitialPassword = false): array
    {
        if ($this->internalToken === '') {
            throw new BridgeException('BRIDGE_NOT_CONFIGURED', '桥未配置 BRIDGE_INTERNAL_TOKEN', 503);
        }
        $resp = $this->send(fn (PendingRequest $h) => $h
            ->withHeaders(['X-Internal-Token' => $this->internalToken])
            ->post($this->baseUrl.'/api/v1/internal/bridge/issue-token', [
                'user_id' => $userId, 'company_id' => $companyId, 'name' => $name,
                'reset_initial_password' => $resetInitialPassword,
            ]));
        if ($resp->status() === 404) {
            throw BridgeException::upstream('users-service 没有 issue-token 接口（overlay 没叠上？先跑 apply-overlay.sh）');
        }
        if ($resp->status() === 401 || $resp->status() === 403) {
            throw BridgeException::upstream('users-service 拒绝签发 Token（BRIDGE_INTERNAL_TOKEN 两边不一致）');
        }
        $this->assertOk($resp, '签发登录令牌');
        $data = (array) $resp->json();
        if (! isset($data['token']) || ! is_string($data['token']) || $data['token'] === '') {
            throw BridgeException::upstream('users-service 返回的 Token 为空');
        }

        return $data;
    }

    /**
     * overlay 注入的 POST /api/v1/internal/bridge/provision-enterprise：为负责人建号（已有则复用）+ 以他为创建者建企业。
     * 契约 v1.1 §4b provision。建库是异步的，provision_status 可能还是 pending。
     *
     * @return array{company_id: int, company_name: string, company_code: string, user_id: int, account_created: bool, company_created: bool, provision_status: ?string}
     */
    public function provisionEnterprise(string $ownerMobile, string $ownerName, string $companyName, string $companyCode, ?int $planId = null): array
    {
        if ($this->internalToken === '') {
            throw new BridgeException('BRIDGE_NOT_CONFIGURED', '桥未配置 BRIDGE_INTERNAL_TOKEN', 503);
        }
        $body = ['owner_mobile' => $ownerMobile, 'owner_name' => $ownerName, 'company_name' => $companyName, 'company_code' => $companyCode];
        if ($planId !== null && $planId > 0) {
            $body['plan_id'] = $planId;
        }
        try {
            // 建企业要建租户库，比普通调用慢
            $resp = Http::timeout(max($this->timeout, 90))->acceptJson()->asJson()
                ->withHeaders(['X-Internal-Token' => $this->internalToken] + ServiceAuth::token())
                ->post($this->baseUrl.'/api/v1/internal/bridge/provision-enterprise', $body);
        } catch (ConnectionException $e) {
            throw BridgeException::upstream('users-service 不可用：'.$e->getMessage());
        }
        if ($resp->status() === 404) {
            throw BridgeException::upstream('users-service 没有 provision-enterprise 接口（overlay 没叠上？先跑 apply-overlay.sh）');
        }
        if ($resp->status() === 401 || $resp->status() === 403) {
            throw BridgeException::upstream('users-service 拒绝建企业（BRIDGE_INTERNAL_TOKEN 两边不一致）');
        }
        if ($resp->status() === 409) {
            throw new BridgeException((string) ($resp->json('code') ?? 'COMPANY_CODE_TAKEN'), (string) ($resp->json('message') ?? '企业编码已存在'), 409);
        }
        $this->assertOk($resp, '创建企业');
        $data = (array) $resp->json();
        if (! isset($data['company_id']) || (int) $data['company_id'] <= 0) {
            throw BridgeException::upstream('users-service 建企业后没有返回 company_id');
        }

        return $data;
    }

    private function send(callable $fn): Response
    {
        try {
            return $fn(Http::timeout($this->timeout)->acceptJson()->asJson()->withHeaders(ServiceAuth::token()));
        } catch (ConnectionException $e) {
            throw BridgeException::upstream('users-service 不可用：'.$e->getMessage());
        }
    }

    private function assertOk(Response $resp, string $what): void
    {
        if ($resp->successful()) {
            return;
        }
        $status = $resp->status();
        $msg = (string) ($resp->json('message') ?? $resp->json('error') ?? '');
        if ($status >= 500) {
            throw BridgeException::upstream("users-service {$what}失败（{$status}）".($msg !== '' ? "：{$msg}" : ''));
        }
        throw new BridgeException('USERS_'.$status, "{$what}失败".($msg !== '' ? "：{$msg}" : ''), $status === 404 ? 404 : 409, [
            'upstream_status' => $status,
            'upstream_code' => $resp->json('code'),
        ]);
    }
}
