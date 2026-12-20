<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 用 Http::fake 模拟 users-service / company-service / 网关 的最小行为（内存态，可断言调用）。
 */
final class PlatformFake
{
    /** @var array<int, array<string, mixed>> users by id */
    public array $users = [];

    /** @var array<int, array<string, mixed>> members by iam id */
    public array $members = [];

    /** @var array<int, array<string, mixed>> depts by id */
    public array $depts = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>, headers: array<string, mixed>}> */
    public array $calls = [];

    public int $nextUserId = 9001;

    public int $nextIamId = 501;

    public int $nextDeptId = 201;

    public int $companyId = 2;

    public int $creatorUserId = 10;

    /** @var array<string, mixed> */
    public array $me = [];

    /** 最近一次 issue-token 请求体 */
    public array $lastIssueTokenBody = [];

    public ?int $quotaFor = null;   // 设为 iam 创建次数阈值 → 之后返回 409 配额

    public int $created = 0;

    /** @var array<int, array<string, mixed>> companies by id（company-service 控制面 + overlay 的 internal/bridge/companies） */
    public array $companies = [];

    public int $nextCompanyId = 30;

    /** @var array<string, mixed>|null 最近一次 provision-enterprise 请求体 */
    public ?array $lastProvisionBody = null;

    public function __construct()
    {
        $this->depts[100] = ['id' => 100, 'parent_id' => null, 'name' => '无限测试企业', 'sort_order' => 0, 'status' => 1];
        $this->companies[$this->companyId] = ['id' => $this->companyId, 'name' => '无限测试企业', 'code' => 'UNLIMITED-TEST', 'status' => 'active', 'creator_user_id' => $this->creatorUserId, 'certified' => false, 'credit_code' => null, 'legal_person' => '', 'certified_at' => null];
    }

    /** @return int company id */
    public function addCompany(string $name, ?string $creditCode = null, ?int $id = null, string $status = 'active'): int
    {
        $id ??= $this->nextCompanyId++;
        $this->companies[$id] = ['id' => $id, 'name' => $name, 'code' => 'C-'.$id, 'status' => $status, 'creator_user_id' => null, 'certified' => $creditCode !== null, 'credit_code' => $creditCode, 'legal_person' => '', 'certified_at' => null];

        return $id;
    }

    public function addUser(string $mobile, ?string $memberStatus = 'active', ?int $id = null): int
    {
        $id ??= $this->nextUserId++;
        $this->users[$id] = ['id' => $id, 'mobile' => $mobile, 'wechat_bound' => false, 'member_status' => $memberStatus];

        return $id;
    }

    public function addMember(int $userId, string $mobile, string $level = 'employee', int $deptId = 100, string $name = '张三', bool $creator = false): int
    {
        $id = $this->nextIamId++;
        $this->members[$id] = [
            'id' => $id, 'user_id' => $userId, 'display_name' => $name, 'employee_no' => null, 'permission_level' => $level,
            'primary_dept_id' => $deptId, 'mobile' => $mobile, 'member_status' => 'active', 'is_creator' => $creator,
            'departments' => [['dept_id' => $deptId, 'dept_name' => $this->depts[$deptId]['name'] ?? '', 'is_primary' => true, 'is_dept_head' => false]],
        ];

        return $id;
    }

    /** 查看人有没有组织管理权限：真实上游看 X-User-Id 是不是超管 / 有授权的管理员；这里简化成「是 X-Company-Id 那家企业的创建者」 */
    private function canManage(Request $req): bool
    {
        $uid = (int) ($req->header('X-User-Id')[0] ?? 0);
        $cid = (int) ($req->header('X-Company-Id')[0] ?? 0);

        return $uid > 0 && $uid === (int) ($this->companies[$cid]['creator_user_id'] ?? 0);
    }

    /** 上游给没有管理权限的查看人的精简成员视图（选人用） */
    private function selectorView(array $mem): array
    {
        return array_diff_key($mem, ['mobile' => 1, 'permission_level' => 1, 'is_creator' => 1]);
    }

    public function install(): void
    {
        Http::fake(fn (Request $req) => $this->handle($req));
    }

    private function handle(Request $req)
    {
        $url = parse_url($req->url());
        $path = $url['path'] ?? '/';
        parse_str($url['query'] ?? '', $query);
        $body = $req->data();
        $method = $req->method();
        $this->calls[] = ['method' => $method, 'path' => $path, 'body' => is_array($body) ? $body : [], 'headers' => $req->headers(), 'query' => $query];
        $host = $url['host'] ?? '';

        if ($host === 'gateway.test') {
            if ($path === '/api/v1/auth/me') {
                $auth = $req->header('Authorization')[0] ?? '';

                return $auth === 'Bearer good-token' ? Http::response($this->me, 200) : Http::response(['message' => 'Unauthenticated.'], 401);
            }

            return Http::response(['message' => 'not found'], 404);
        }

        if ($host === 'users.test') {
            return $this->users($method, $path, $query, is_array($body) ? $body : [], $req);
        }
        if ($host === 'company.test') {
            return $this->company($method, $path, $query, is_array($body) ? $body : [], $req);
        }

        return Http::response(['message' => 'unknown host'], 500);
    }

    private function users(string $method, string $path, array $query, array $body, Request $req)
    {
        if ($path === '/api/v1/users/lookup') {
            foreach ($this->users as $u) {
                if ($u['mobile'] === ($query['mobile'] ?? '')) {
                    return Http::response($u, 200);
                }
            }

            return Http::response(['code' => 'USER_NOT_FOUND', 'message' => '用户不存在'], 404);
        }
        if ($path === '/api/v1/users/search-mobile') {
            $ids = [];
            foreach ($this->users as $u) {
                if (str_contains((string) $u['mobile'], (string) ($query['q'] ?? ''))) {
                    $ids[] = $u['id'];
                }
            }

            return Http::response(['user_ids' => $ids], 200);
        }
        if ($path === '/api/v1/internal/bridge/issue-token') {
            if (($req->header('X-Internal-Token')[0] ?? '') !== 'test-internal-token') {
                return Http::response(['message' => 'forbidden'], 403);
            }

            $this->lastIssueTokenBody = $body;

            return Http::response(['token' => '77|plain-token-'.$body['user_id'].'-'.$body['company_id'], 'expires_at' => null, 'user_id' => $body['user_id'], 'company_id' => $body['company_id'], 'password_reset' => (bool) ($body['reset_initial_password'] ?? false)], 200);
        }
        if ($path === '/api/v1/internal/bridge/provision-enterprise') {
            if (($req->header('X-Internal-Token')[0] ?? '') !== 'test-internal-token') {
                return Http::response(['message' => 'forbidden'], 403);
            }
            $this->lastProvisionBody = $body;
            foreach ($this->companies as $c) {
                if (strcasecmp((string) $c['code'], (string) $body['company_code']) === 0) {
                    return Http::response(['code' => 'COMPANY_CODE_TAKEN', 'message' => '企业编码已存在'], 409);
                }
            }
            $userId = null;
            foreach ($this->users as $u) {
                if ($u['mobile'] === $body['owner_mobile']) {
                    $userId = $u['id'];
                }
            }
            $accountCreated = $userId === null;
            $userId ??= $this->addUser($body['owner_mobile'], null);
            $cid = $this->nextCompanyId++;
            $this->companies[$cid] = ['id' => $cid, 'name' => $body['company_name'], 'code' => $body['company_code'], 'status' => 'active', 'creator_user_id' => $userId, 'certified' => false, 'credit_code' => null, 'legal_person' => '', 'certified_at' => null];

            return Http::response(['company_id' => $cid, 'company_name' => $body['company_name'], 'company_code' => $body['company_code'], 'user_id' => $userId, 'account_created' => $accountCreated, 'company_created' => true, 'permission_level' => 'super_admin', 'provision_status' => 'pending'], 201);
        }

        return Http::response(['message' => 'not found '.$path], 404);
    }

    private function company(string $method, string $path, array $query, array $body, Request $req)
    {
        if (preg_match('#^/api/v1/companies/(\d+)$#', $path, $m)) {
            $cid = (int) $m[1];
            if (! isset($this->companies[$cid])) {
                return Http::response(['code' => 'COMPANY_NOT_FOUND', 'message' => '企业不存在'], 404);
            }
            if ($method === 'PUT') {
                $this->companies[$cid] = array_merge($this->companies[$cid], array_intersect_key($body, ['name' => 1, 'contact' => 1, 'address' => 1]));
            }

            return Http::response($this->companies[$cid] + ['provision_status' => 'ready'], 200);
        }
        if ($path === '/api/v1/internal/bridge/companies') {
            if (($req->header('X-Internal-Token')[0] ?? '') !== 'test-internal-token') {
                return Http::response(['message' => 'forbidden'], 403);
            }
            $norm = static fn (string $s): string => mb_strtolower(preg_replace('/\s+/u', '', mb_convert_kana(trim($s), 'as', 'UTF-8')) ?? $s);
            $items = array_values(array_filter($this->companies, function (array $c) use ($query, $norm): bool {
                if (isset($query['id'])) {
                    return (int) $c['id'] === (int) $query['id'];
                }
                if (isset($query['name'])) {
                    return $norm((string) $c['name']) === $norm((string) $query['name']);
                }

                return str_contains((string) $c['name'], (string) ($query['keyword'] ?? ''));
            }));
            $items = array_slice($items, 0, (int) ($query['limit'] ?? 20));

            return Http::response(['items' => $items, 'total' => count($items)], 200);
        }
        if ((int) ($req->header('X-Company-Id')[0] ?? 0) !== $this->companyId) {
            return Http::response(['code' => 'COMPANY_NOT_FOUND', 'message' => '企业不存在'], 404);
        }
        $operator = (int) ($req->header('X-User-Id')[0] ?? 0);
        $needsOperator = in_array($method, ['POST', 'PATCH', 'DELETE'], true);
        if ($needsOperator && $operator <= 0) {
            return Http::response(['code' => 'MISSING_USER_ID', 'message' => '缺少操作者'], 422);
        }

        if ($path === '/api/v1/org/depts/tree') {
            return Http::response(['items' => $this->tree(null)], 200);
        }
        if ($path === '/api/v1/org/depts' && $method === 'POST') {
            $parent = isset($body['parent_id']) ? (int) $body['parent_id'] : null;
            if ($parent === null) {
                return Http::response(['message' => '根部门已存在，必须指定上级部门'], 409);
            }
            foreach ($this->depts as $d) {
                if ($d['parent_id'] === $parent && $d['name'] === $body['name']) {
                    return Http::response(['message' => '同级下已有同名部门'], 409);
                }
            }
            $id = $this->nextDeptId++;
            $this->depts[$id] = ['id' => $id, 'parent_id' => $parent, 'name' => $body['name'], 'sort_order' => (int) ($body['sort_order'] ?? 0), 'status' => 1];

            return Http::response($this->depts[$id], 201);
        }
        if (preg_match('#^/api/v1/org/depts/(\d+)/move$#', $path, $m) && $method === 'PATCH') {
            $id = (int) $m[1];
            if (! isset($this->depts[$id])) {
                return Http::response(['message' => '部门不存在'], 404);
            }
            $this->depts[$id]['parent_id'] = isset($body['parent_id']) ? (int) $body['parent_id'] : null;

            return Http::response($this->depts[$id], 200);
        }
        if (preg_match('#^/api/v1/org/depts/(\d+)$#', $path, $m)) {
            $id = (int) $m[1];
            if (! isset($this->depts[$id])) {
                return Http::response(['message' => '部门不存在'], 404);
            }
            if ($method === 'PATCH') {
                $this->depts[$id] = array_merge($this->depts[$id], array_intersect_key($body, ['name' => 1, 'sort_order' => 1]));

                return Http::response($this->depts[$id], 200);
            }
            if ($method === 'DELETE') {
                foreach ($this->members as $mem) {
                    if ((int) $mem['primary_dept_id'] === $id) {
                        return Http::response(['message' => '部门下还有成员'], 409);
                    }
                }
                foreach ($this->depts as $d) {
                    if ($d['parent_id'] === $id) {
                        return Http::response(['message' => '部门下还有子部门'], 409);
                    }
                }
                unset($this->depts[$id]);

                return Http::response(['message' => '已删除'], 200);
            }
        }

        if ($path === '/api/v1/org/members' && $method === 'GET') {
            $kw = (string) ($query['keyword'] ?? '');
            $level = (string) ($query['permission_level'] ?? '');
            // 复核 R2-03：照真实上游（company-service OrgMemberService）的行为——没有 X-User-Id（查看人没有管理权限）时
            // keyword 不按手机号搜，列表项也不含 mobile / permission_level / is_creator
            $manage = $this->canManage($req);
            $items = array_values(array_filter($this->members, function (array $mem) use ($kw, $level, $manage): bool {
                if ($kw !== '' && ! ($manage && str_contains((string) $mem['mobile'], $kw)) && ! str_contains((string) $mem['display_name'], $kw)) {
                    return false;
                }
                if ($level !== '' && $mem['permission_level'] !== $level) {
                    return false;
                }

                return true;
            }));

            if (! $manage) {
                $items = array_map(fn (array $mem): array => $this->selectorView($mem), $items);
            }

            return Http::response(['items' => $items, 'total' => count($items), 'page' => 1, 'page_size' => 100], 200);
        }
        if ($path === '/api/v1/org/members' && $method === 'POST') {
            foreach ($this->members as $mem) {
                if ($mem['mobile'] === $body['mobile']) {
                    return Http::response(['message' => '该用户已是本企业成员'], 409);
                }
            }
            if ($this->quotaFor !== null && $this->created >= $this->quotaFor) {
                return Http::response(['code' => 'PLAN_ROLE_QUOTA_EXCEEDED', 'message' => '管理员席位已满', 'role' => $body['permission_level'], 'used' => 1, 'limit' => 1], 409);
            }
            $userId = null;
            foreach ($this->users as $u) {
                if ($u['mobile'] === $body['mobile']) {
                    $userId = $u['id'];
                }
            }
            $userId ??= $this->addUser($body['mobile']);
            $this->users[$userId]['member_status'] = 'active';
            $this->created++;
            $deptId = (int) ($body['dept_id'] ?? ($body['departments'][0]['dept_id'] ?? 100));
            $id = $this->addMember($userId, $body['mobile'], $body['permission_level'], $deptId, $body['display_name']);
            if (isset($body['employee_no'])) {
                $this->members[$id]['employee_no'] = $body['employee_no'];
            }

            return Http::response($this->members[$id], 201);
        }
        if (preg_match('#^/api/v1/org/internal/platform-users/(\d+)/profile$#', $path, $m)) {
            foreach ($this->members as $mem) {
                if ((int) $mem['user_id'] === (int) $m[1]) {
                    return Http::response(['user_id' => $mem['user_id'], 'display_name' => $mem['display_name'], 'permission_level' => $mem['permission_level'], 'avatar_file_id' => null], 200);
                }
            }

            return Http::response(['message' => '成员不存在'], 404);
        }
        if (preg_match('#^/api/v1/org/members/(\d+)$#', $path, $m)) {
            $id = (int) $m[1];
            if (! isset($this->members[$id])) {
                return Http::response(['message' => '成员不存在'], 404);
            }
            if ($method === 'GET') {
                return Http::response($this->canManage($req) ? $this->members[$id] : $this->selectorView($this->members[$id]), 200);
            }
            if ($method === 'PATCH') {
                $mem = &$this->members[$id];
                foreach (['display_name', 'employee_no', 'permission_level', 'member_status', 'primary_dept_id'] as $k) {
                    if (array_key_exists($k, $body)) {
                        $mem[$k] = $body[$k];
                    }
                }
                if (isset($body['departments'])) {
                    $mem['departments'] = array_map(fn (array $d) => ['dept_id' => (int) $d['dept_id'], 'dept_name' => '', 'is_primary' => true, 'is_dept_head' => false], $body['departments']);
                    $mem['primary_dept_id'] = (int) ($body['primary_dept_id'] ?? $body['departments'][0]['dept_id']);
                }
                unset($mem);

                return Http::response($this->members[$id], 200);
            }
            if ($method === 'DELETE') {
                $uid = (int) $this->members[$id]['user_id'];
                unset($this->members[$id]);
                if (isset($this->users[$uid])) {
                    $this->users[$uid]['member_status'] = null;
                }

                return Http::response(['message' => '已删除'], 200);
            }
        }

        return Http::response(['message' => 'not found '.$method.' '.$path], 404);
    }

    private function tree(?int $parent): array
    {
        $out = [];
        foreach ($this->depts as $d) {
            if ($d['parent_id'] === $parent) {
                $node = $d;
                $node['children'] = $this->tree((int) $d['id']);
                $out[] = $node;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function callsTo(string $method, string $pathRegex): array
    {
        return array_values(array_filter($this->calls, fn (array $c): bool => $c['method'] === $method && preg_match($pathRegex, $c['path']) === 1));
    }
}
