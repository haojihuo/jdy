<?php

namespace App\Bridge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * company-service（127.0.0.1:9207）内网客户端：企业信息、部门树、成员（/org/*）。
 * 上下文头与网关转发时一致：X-Company-Id（企业）、X-User-Id（操作者，必须是真实用户 id，写操作必填）。
 */
final class CompanyClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeout,
        private readonly string $internalToken = '',
    ) {}

    // ---------------------------------------------------------------- 企业

    /**
     * 单个企业（id / name / code / status / creator_user_id ...）。
     * 上游 2026-10-29 9a87983b 起 GET /api/v1/companies/{id} 要用户 Bearer，桥没有用户态会 401；
     * 配了 BRIDGE_INTERNAL_TOKEN 时改走 overlay 的 GET /api/v1/internal/bridge/companies?id=（字段齐全），没配才退回老接口。
     *
     * @return array<string, mixed>|null
     */
    /** @var array<int, ?int> 企业 id → 创建者 user_id（一次请求内缓存） */
    private array $viewers = [];

    public function company(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        if ($this->internalToken !== '') {
            foreach ($this->searchCompanies(['id' => $companyId, 'limit' => 1], $this->internalToken) as $c) {
                if ((int) ($c['id'] ?? 0) === $companyId) {
                    return $c;
                }
            }

            return null;
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->get($this->baseUrl.'/api/v1/companies/'.$companyId));
        if ($resp->status() === 404) {
            return null;
        }
        $this->assertOk($resp, '查询企业');
        $data = $resp->json();

        return is_array($data) && isset($data['id']) ? $data : null;
    }

    /**
     * 改企业基本信息（上游 PUT /companies/{id}：name / contact / address）。TENANT_PROFILE 同步机构名用。
     *
     * @param  array<string, mixed>  $patch
     */
    public function updateCompany(int $companyId, array $patch): void
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->put($this->baseUrl.'/api/v1/companies/'.$companyId, $patch));
        $this->assertOk($resp, '更新企业信息');
    }

    /**
     * overlay 注入的 GET /api/v1/internal/bridge/companies：按 id / 机构名（精确，忽略全半角与空白）/ 关键字搜企业，带认证信息。
     * 契约 v1.1 §4b 机构自助开通用。
     *
     * @param  array{id?: int, name?: string, keyword?: string, limit?: int}  $query
     * @return list<array{id: int, name: string, code: string, status: string, creator_user_id: ?int, certified: bool, credit_code: ?string, legal_person: string, certified_at: ?string}>
     */
    public function searchCompanies(array $query, string $internalToken): array
    {
        if ($internalToken === '') {
            throw new BridgeException('BRIDGE_NOT_CONFIGURED', '桥未配置 BRIDGE_INTERNAL_TOKEN', 503);
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders(['X-Internal-Token' => $internalToken])
            ->get($this->baseUrl.'/api/v1/internal/bridge/companies', $query));
        if ($resp->status() === 404) {
            throw BridgeException::upstream('company-service 没有 internal/bridge/companies 接口（overlay 没叠上？先跑 apply-overlay.sh）');
        }
        if ($resp->status() === 403) {
            throw BridgeException::upstream('company-service 拒绝桥的内部调用（BRIDGE_INTERNAL_TOKEN 两边不一致）');
        }
        $this->assertOk($resp, '检索企业');
        $items = $resp->json('items');

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    // ---------------------------------------------------------------- 部门

    /**
     * 整棵部门树（嵌套 children）。
     *
     * @return list<array<string, mixed>>
     */
    public function deptTree(int $companyId): array
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId))
            ->get($this->baseUrl.'/api/v1/org/depts/tree'));
        $this->assertOk($resp, '读取部门树');
        $items = $resp->json('items');

        return is_array($items) ? array_values($items) : [];
    }

    /**
     * 拍平部门树 → [id => {id, parent_id, name, sort_order, status, depth}]
     *
     * @param  list<array<string, mixed>>  $tree
     * @return array<int, array<string, mixed>>
     */
    public static function flattenDepts(array $tree): array
    {
        $out = [];
        $walk = function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $n) {
                if (! is_array($n) || ! isset($n['id'])) {
                    continue;
                }
                $children = $n['children'] ?? [];
                unset($n['children']);
                $out[(int) $n['id']] = $n;
                if (is_array($children) && $children !== []) {
                    $walk($children);
                }
            }
        };
        $walk($tree);

        return $out;
    }

    /** @return array<string, mixed> */
    public function createDept(int $companyId, int $operatorId, ?int $parentId, string $name, int $sort = 0): array
    {
        $body = ['name' => $name, 'sort_order' => max(0, $sort)];
        if ($parentId !== null && $parentId > 0) {
            $body['parent_id'] = $parentId;
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId, $operatorId))
            ->post($this->baseUrl.'/api/v1/org/depts', $body));
        $this->assertOk($resp, '创建部门');

        return (array) $resp->json();
    }

    /** @param array<string, mixed> $patch name / sort_order */
    public function updateDept(int $companyId, int $operatorId, int $deptId, array $patch): void
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId, $operatorId))
            ->patch($this->baseUrl.'/api/v1/org/depts/'.$deptId, $patch));
        $this->assertOk($resp, '更新部门');
    }

    public function moveDept(int $companyId, int $operatorId, int $deptId, ?int $parentId, ?int $sort = null): void
    {
        $body = ['parent_id' => $parentId];
        if ($sort !== null) {
            $body['sort_order'] = max(0, $sort);
        }
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId, $operatorId))
            ->patch($this->baseUrl.'/api/v1/org/depts/'.$deptId.'/move', $body));
        $this->assertOk($resp, '移动部门');
    }

    /** 删不掉（有成员 / 有子部门）返回 false，不抛 */
    public function deleteDept(int $companyId, int $operatorId, int $deptId): bool
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId, $operatorId))
            ->delete($this->baseUrl.'/api/v1/org/depts/'.$deptId));
        if ($resp->status() === 404) {
            return true;
        }
        if ($resp->status() === 409 || $resp->status() === 422) {
            return false;
        }
        $this->assertOk($resp, '删除部门');

        return true;
    }

    // ---------------------------------------------------------------- 成员

    /**
     * 成员列表（分页）。keyword 会同时匹配姓名 / 工号 / 手机号。
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function members(int $companyId, array $query = []): array
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->viewCtx($companyId))
            ->get($this->baseUrl.'/api/v1/org/members', $query));
        $this->assertOk($resp, '读取成员列表');
        $data = (array) $resp->json();
        $data['items'] = is_array($data['items'] ?? null) ? array_values($data['items']) : [];

        return $data;
    }

    /**
     * 全量成员（翻页取完，上限 maxPages 页 × 100）。
     *
     * @return list<array<string, mixed>>
     */
    public function allMembers(int $companyId, int $maxPages = 50): array
    {
        $all = [];
        for ($page = 1; $page <= $maxPages; $page++) {
            $res = $this->members($companyId, ['page' => $page, 'page_size' => 100]);
            foreach ($res['items'] as $it) {
                $all[] = $it;
            }
            if (count($res['items']) < 100 || count($all) >= (int) ($res['total'] ?? 0)) {
                break;
            }
        }

        return $all;
    }

    /** 按手机号精确找企业成员（列表接口 keyword 是模糊匹配，这里再精确比一次） */
    public function findMemberByMobile(int $companyId, string $mobile): ?array
    {
        $res = $this->members($companyId, ['keyword' => $mobile, 'page' => 1, 'page_size' => 20]);
        foreach ($res['items'] as $it) {
            if ((string) ($it['mobile'] ?? '') === $mobile) {
                return $it;
            }
        }

        return null;
    }

    /** 按平台 user_id 找企业成员 */
    public function findMemberByUserId(int $companyId, int $userId): ?array
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId))
            ->get($this->baseUrl.'/api/v1/org/internal/platform-users/'.$userId.'/profile'));
        if ($resp->status() === 404) {
            return null;
        }
        $this->assertOk($resp, '查询成员');
        $data = $resp->json();

        return is_array($data) && isset($data['user_id']) ? $data : null;
    }

    /** @return array<string, mixed>|null */
    public function member(int $companyId, int $iamId): ?array
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->viewCtx($companyId))
            ->get($this->baseUrl.'/api/v1/org/members/'.$iamId));
        if ($resp->status() === 404) {
            return null;
        }
        $this->assertOk($resp, '查询成员');
        $data = $resp->json();

        return is_array($data) && isset($data['id']) ? $data : null;
    }

    /**
     * 新建成员（上游会自动建平台账号 + 加入企业）。
     *
     * @param  array<string, mixed>  $data  mobile, display_name, permission_level, dept_id|departments, employee_no?, email?
     * @return array<string, mixed>
     */
    public function createMember(int $companyId, int $operatorId, array $data): array
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId, $operatorId))
            ->post($this->baseUrl.'/api/v1/org/members', $data));
        $this->assertOk($resp, '添加成员');

        return (array) $resp->json();
    }

    /**
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public function updateMember(int $companyId, int $operatorId, int $iamId, array $patch): array
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId, $operatorId))
            ->patch($this->baseUrl.'/api/v1/org/members/'.$iamId, $patch));
        $this->assertOk($resp, '更新成员');

        return (array) $resp->json();
    }

    /** 移出企业（不删平台账号） */
    public function removeMember(int $companyId, int $operatorId, int $iamId): void
    {
        $resp = $this->send(fn (PendingRequest $h) => $h->withHeaders($this->ctx($companyId, $operatorId))
            ->delete($this->baseUrl.'/api/v1/org/members/'.$iamId));
        if ($resp->status() === 404) {
            return;
        }
        $this->assertOk($resp, '移出成员');
    }

    // ---------------------------------------------------------------- 内部

    /** @return array<string, string> */
    private function ctx(int $companyId, ?int $operatorId = null): array
    {
        $h = ['X-Company-Id' => (string) $companyId];
        if ($operatorId !== null && $operatorId > 0) {
            $h['X-User-Id'] = (string) $operatorId;
        }

        return $h;
    }

    /**
     * 读成员用的请求头：必须带一个「有组织管理权限的人」做 X-User-Id（复核 R2-03）。
     *
     * 上游成员列表 / 详情在没有 X-User-Id（或这个人没有管理权限）时只返回选人用的精简字段：
     * 没有 mobile、permission_level、is_creator，keyword 也不按手机号搜。原来这里只带 X-Company-Id，
     * 所以线上「按手机号找成员」恒找不到人、拿到的成员也看不出是不是超管。
     * 这里统一用企业创建者当查看人（创建者一定是超管）；取不到创建者就不带，调用方要自己按「看不到等级」处理。
     *
     * @return array<string, string>
     */
    private function viewCtx(int $companyId): array
    {
        if (! array_key_exists($companyId, $this->viewers)) {
            $c = $this->company($companyId);
            $this->viewers[$companyId] = isset($c['creator_user_id']) && (int) $c['creator_user_id'] > 0 ? (int) $c['creator_user_id'] : null;
        }

        return $this->ctx($companyId, $this->viewers[$companyId]);
    }

    /** 企业创建者的平台 user_id；取不到返回 null */
    public function creatorUserId(int $companyId): ?int
    {
        $this->viewCtx($companyId);

        return $this->viewers[$companyId];
    }

    private function send(callable $fn): Response
    {
        try {
            return $fn(Http::timeout($this->timeout)->acceptJson()->asJson()->withHeaders(ServiceAuth::token()));
        } catch (ConnectionException $e) {
            throw BridgeException::upstream('company-service 不可用：'.$e->getMessage());
        }
    }

    private function assertOk(Response $resp, string $what): void
    {
        if ($resp->successful()) {
            return;
        }
        $status = $resp->status();
        $msg = (string) ($resp->json('message') ?? $resp->json('error') ?? '');
        if ($status >= 500 || $status === 503) {
            throw BridgeException::upstream("company-service {$what}失败（{$status}）".($msg !== '' ? "：{$msg}" : ''));
        }
        $code = (string) ($resp->json('code') ?? ('COMPANY_'.$status));

        throw new BridgeException($code, "{$what}失败".($msg !== '' ? "：{$msg}" : ''), $status === 404 ? 404 : 409, [
            'upstream_status' => $status,
        ]);
    }
}
