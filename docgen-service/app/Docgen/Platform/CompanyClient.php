<?php

namespace App\Docgen\Platform;

use App\Docgen\Tenancy\CompanyContext;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * 只读地问平台 company-service。企业号只从 CompanyContext 取（调用方传不进来），用户号不大于 0 直接拒绝。
 * 问不到的一律按「没有权限」算；放在 strictly() 里问时，问不到抛 PlatformUnavailable（worker 用：过一会儿再试，不能当成没有）。
 */
class CompanyClient
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly string $baseUrl,
        private readonly int $ttl,
        private readonly int $timeout,
        private readonly ?FormsClient $forms = null,
    ) {}

    private bool $strict = false;

    /**
     * 这一段里「问不到」和「没有」分开：连不上、超时、对方 5xx 或限流都抛 PlatformUnavailable。
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public function strictly(callable $do): mixed
    {
        $before = $this->strict;
        $this->strict = true;
        try {
            return $do();
        } finally {
            $this->strict = $before;
        }
    }

    /** 对方有没有给出算数的回答 */
    private function answered(Response $resp): Response
    {
        if ($this->strict && ($resp->serverError() || in_array($resp->status(), [401, 408, 425, 429], true))) {
            throw new PlatformUnavailable('company-service '.$resp->status());
        }

        return $resp;
    }

    private function unreachable(string $event, Throwable $e): void
    {
        Log::warning('docgen.company.'.$event, ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);
        if ($this->strict) {
            throw $e instanceof PlatformUnavailable ? $e : new PlatformUnavailable(class_basename($e), 0, $e);
        }
    }

    /** super_admin / admin / employee */
    public function permissionLevel(int $userId): string
    {
        $companyId = $this->context->id();
        if ($userId <= 0) {
            return 'employee';
        }

        $key = "docgen:level:{$companyId}:{$userId}";
        $known = Cache::get($key);
        if (is_string($known)) {
            return $known;
        }
        try {
            $resp = $this->answered($this->as($userId)->get($this->baseUrl.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]));
        } catch (Throwable $e) {
            $this->unreachable('level_failed', $e);

            return 'employee';
        }
        $level = $resp->successful() ? (string) ($resp->json('permission_level') ?? '') : '';
        $level = in_array($level, ['super_admin', 'admin', 'employee'], true) ? $level : 'employee';
        if (! $resp->serverError()) {   // 对方出错时的「普通成员」不记，免得恢复以后还错一分钟
            Cache::put($key, $level, $this->ttl);
        }

        return $level;
    }

    /** 这个人对这个栏目的数据权限。不缓存：权限刚收回就要生效。 */
    public function effectiveAccess(int $userId, int $systemId, int $columnId): FormAccess
    {
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return FormAccess::denied();
        }
        try {
            $resp = $this->answered($this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish/effective-access"));
            if (! $resp->successful() || ! is_array($resp->json())) {
                return FormAccess::denied();
            }

            return FormAccess::fromPayload($resp->json());
        } catch (Throwable $e) {
            $this->unreachable('access_failed', $e);

            return FormAccess::denied();
        }
    }

    /**
     * 栏目现在发布的是哪一版表单定义。要用有设计权限的人的身份问（配规则的管理员）。
     * 没发布、没权限、问不到都返回 null。
     */
    public function publishedDefinitionId(int $userId, int $systemId, int $columnId): ?int
    {
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return null;
        }
        try {
            $resp = $this->answered($this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish"));
            if (! $resp->successful()) {
                return null;
            }
            $id = (int) ($resp->json('definition_id') ?? 0);
            $published = $resp->json('id') !== null;

            if (! $published || $id > 0) {
                return $published ? $id : null;
            }

            // AI 导入 / 从栏目页点「发布」的表单，发布记录里没有写表单版本号（definition_id 为空），以前在这里被当成「还没发布」（DG1）。
            // 平台填单用的就是这个栏目最新保存的那一版，这里按同一个口径取；只读，不回写发布记录。
            return $this->forms?->latestDefinitionId($userId, $systemId, $columnId);
        } catch (Throwable $e) {
            $this->unreachable('publish_failed', $e);

            return null;
        }
    }

    /**
     * 这个人有没有这张表单的设计权限。和 publishedDefinitionId 问的是同一个接口，但不看发没发布：
     * 表单撤销发布、栏目删掉以后，规则还得能停、能删。问不到按没有算。
     */
    public function canDesign(int $userId, int $systemId, int $columnId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if ($this->permissionLevel($userId) === 'super_admin') {
            return true;
        }
        try {
            $status = $this->answered($this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish"))->status();

            return $status === 200 || $status === 404 || $status === 422;
        } catch (Throwable $e) {
            $this->unreachable('design_failed', $e);

            return false;
        }
    }

    /**
     * 这个平台用户是不是本企业的成员（生成前核对「以谁的名义」那个人，防止把记录建到别的企业的人名下）。
     * 问不到按不是算。注意：这个接口（OrgMemberService::platformUserProfile）不看在职状态，已离职的成员也回 200。
     */
    public function isMember(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            $resp = $this->answered($this->as($userId)->get($this->baseUrl."/api/v1/org/internal/platform-users/{$userId}/profile"));

            return $resp->successful() && (int) ($resp->json('user_id') ?? 0) === $userId;
        } catch (Throwable $e) {
            $this->unreachable('member_failed', $e);

            return false;
        }
    }

    /**
     * 表单成员字段里存的是组织成员号（iam_user.id），不是平台用户号；两套编号各自自增，不能混着认
     * （上游 workflow-service ApproverResolver::fromMemberField 也是这么换算的）。
     * 这里按组织成员号问出平台用户号；问的是本企业的组织表，别的企业的成员号问不到。问不到返回 null。
     *
     * @param  int  $asUserId  用谁的身份问（配规则的管理员）
     */
    public function memberUserId(int $asUserId, int $orgMemberId): ?int
    {
        $userId = (int) ($this->orgMember($asUserId, $orgMemberId)['user_id'] ?? 0);

        return $userId > 0 ? $userId : null;
    }

    /**
     * 本企业的一个组织成员：组织成员号、姓名、平台用户号。问的是本企业的组织表，别的企业的成员号问不到。
     * 问不到返回 null。成员字段里存的值就是 {id: 组织成员号, name: 姓名}。
     *
     * @return array{id: int, name: string, user_id: int, dept_id: int, dept_name: string, status: string}|null  status：active 在职 / frozen 冻结 / 空串 = 没问到
     */
    public function orgMember(int $asUserId, int $orgMemberId): ?array
    {
        if ($asUserId <= 0 || $orgMemberId <= 0) {
            return null;
        }
        try {
            $resp = $this->answered($this->as($asUserId)->get($this->baseUrl."/api/v1/org/members/{$orgMemberId}"));
            if (! $resp->successful() || (int) ($resp->json('id') ?? 0) !== $orgMemberId) {
                return null;
            }
            $name = '';
            foreach (['display_name', 'name', 'real_name', 'nickname'] as $key) {
                if (is_string($resp->json($key)) && trim($resp->json($key)) !== '') {
                    $name = trim($resp->json($key));
                    break;
                }
            }

            return [
                'id' => $orgMemberId, 'name' => $name, 'user_id' => (int) ($resp->json('user_id') ?? 0),
                // 主部门：部门字段里存的就是 {id: 部门号, name: 部门名}
                'dept_id' => (int) ($resp->json('primary_dept_id') ?? 0),
                'dept_name' => is_string($resp->json('primary_department_name')) ? trim($resp->json('primary_department_name')) : '',
                'status' => is_string($resp->json('member_status')) ? $resp->json('member_status') : '',
            ];
        } catch (Throwable $e) {
            $this->unreachable('org_member_failed', $e);

            return null;
        }
    }

    /**
     * 本企业的全部部门（含停用的）。问不到返回空数组（严格模式下抛 PlatformUnavailable）。
     *
     * @return array<int, array{name: string, enabled: bool}>
     */
    public function departments(int $asUserId): array
    {
        try {
            $resp = $this->answered($this->as($asUserId)->get($this->baseUrl.'/api/v1/org/depts/tree'));
            if (! $resp->successful() || ! is_array($resp->json('items'))) {
                throw new PlatformUnavailable('company-service '.$resp->status());
            }
            $out = [];
            $todo = $resp->json('items');
            while ($todo !== []) {
                $dept = array_pop($todo);
                if (! is_array($dept) || (int) ($dept['id'] ?? 0) <= 0) {
                    continue;
                }
                $out[(int) $dept['id']] = ['name' => trim((string) ($dept['name'] ?? '')), 'enabled' => ! isset($dept['status']) || (int) $dept['status'] === 1];
                foreach (is_array($dept['children'] ?? null) ? $dept['children'] : [] as $child) {
                    $todo[] = $child;
                }
            }

            return $out;
        } catch (Throwable $e) {
            $this->unreachable('depts_failed', $e);

            return [];
        }
    }

    /**
     * 一个部门（含下级部门）里的成员。问不到返回 null。
     *
     * @return array<int, string>|null  平台用户号 => 姓名
     */
    public function membersOfDept(int $asUserId, int $deptId): ?array
    {
        return $deptId > 0 ? $this->members($asUserId, ['dept_id' => $deptId], null) : [];
    }

    /**
     * 某几种身份（super_admin / admin）的成员。问不到返回 null。
     *
     * @param  list<string>  $levels
     * @return array<int, string>|null
     */
    public function membersByLevel(int $asUserId, array $levels): ?array
    {
        return $this->members($asUserId, ['permission_level' => implode(',', $levels)], $levels);
    }

    /**
     * 这个平台用户在本企业的在职情况：active 在职 / frozen 冻结 / gone 已经不在企业里。
     * 只在要说清「规则为什么停了」时问，要翻成员列表，别用在每次都走的路上。列表翻不到、又确实是成员的按在职算。
     */
    public function memberStatus(int $userId): string
    {
        if (! $this->isMember($userId)) {
            return 'gone';
        }
        try {
            for ($page = 1; $page <= 20; $page++) {
                $items = $this->answered($this->as($userId)->get($this->baseUrl.'/api/v1/org/members', ['page' => $page, 'page_size' => 100]))->json('items');
                foreach (is_array($items) ? $items : [] as $m) {
                    if (is_array($m) && (int) ($m['user_id'] ?? 0) === $userId) {
                        return ($m['member_status'] ?? '') === 'frozen' ? 'frozen' : 'active';
                    }
                }
                if (! is_array($items) || count($items) < 100) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->unreachable('member_status_failed', $e);
        }

        return 'active';
    }

    /** 平台用户在本企业的姓名；问不到、不是成员返回空串 */
    public function memberName(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/org/internal/platform-users/{$userId}/profile");

            return $resp->successful() ? trim((string) ($resp->json('display_name') ?? '')) : '';
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<string>|null  $levels  只要这几种身份。成员接口在询问人没有组织管理权限时会忽略身份条件，
     *                                     所以拿回来以后逐个再核一遍，绝不能当成「全公司都是管理员」
     * @return array<int, string>|null
     */
    private function members(int $asUserId, array $query, ?array $levels): ?array
    {
        if ($asUserId <= 0) {
            return null;
        }
        $out = [];
        try {
            for ($page = 1; $page <= 20; $page++) {
                $resp = $this->as($asUserId)->get($this->baseUrl.'/api/v1/org/members', $query + ['page' => $page, 'page_size' => 100]);
                $items = $resp->successful() ? $resp->json('items') : null;
                if (! is_array($items)) {
                    return null;
                }
                foreach ($items as $m) {
                    $userId = is_array($m) ? (int) ($m['user_id'] ?? 0) : 0;
                    if ($userId <= 0) {
                        continue;
                    }
                    if ($levels !== null) {
                        $level = is_string($m['permission_level'] ?? null) && $m['permission_level'] !== '' ? $m['permission_level'] : $this->permissionLevel($userId);
                        if (! in_array($level, $levels, true)) {
                            continue;
                        }
                    }
                    $out[$userId] = is_string($m['display_name'] ?? null) ? trim($m['display_name']) : '';
                }
                if (count($items) < 100) {
                    break;
                }
            }
        } catch (Throwable $e) {
            Log::warning('docgen.company.members_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return null;
        }

        return $out;
    }

    /**
     * 这个人在某个系统里看得到的栏目：[栏目号 => ['name' => 名称, 'node_type' => 类型]]。
     * 取不到返回空数组。
     *
     * @return array<int, array{name: string, node_type: string}>
     */
    public function visibleColumns(int $userId, int $systemId): array
    {
        $companyId = $this->context->id();
        if ($userId <= 0 || $systemId <= 0) {
            return [];
        }

        return Cache::remember("docgen:cols:{$companyId}:{$userId}:{$systemId}", $this->ttl, function () use ($userId, $systemId): array {
            try {
                $resp = $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/visible-tree");
                if (! $resp->successful() || ! is_array($resp->json())) {
                    return [];
                }
                $out = [];
                $this->flattenTree($resp->json(), $out);

                return $out;
            } catch (Throwable $e) {
                Log::warning('docgen.company.columns_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

                return [];
            }
        });
    }

    /** 有没有「表单设计维护」权限（和网关表单设计器、审批流程、打印模板问的是同一个接口）。不缓存；问不到返回 null。 */
    public function canMaintainForms(int $userId): ?bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl.'/api/v1/form-designer/maintain-access');

            return $resp->successful() ? $resp->json('access') === 'edit' : null;
        } catch (Throwable $e) {
            Log::warning('docgen.company.maintain_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * 在这个人搭建范围里的系统号。不缓存：范围刚收回就要生效。平台明确说没有（403）返回空数组，问不到返回 null。
     *
     * @return list<int>|null
     */
    public function designableSystemIds(int $userId): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl.'/api/v1/system-apps/designable');
            if ($resp->status() === 403) {
                return [];
            }
            $items = $resp->successful() ? ($resp->json('items') ?? $resp->json()) : null;
            if (! is_array($items)) {
                return null;
            }

            return array_values(array_filter(array_map(static fn ($i): int => is_array($i) ? (int) ($i['id'] ?? 0) : 0, $items)));
        } catch (Throwable $e) {
            Log::warning('docgen.company.designable_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @param  array<int, array{name: string, node_type: string}>  $out */
    private function flattenTree(mixed $node, array &$out, int $depth = 0): void
    {
        if (! is_array($node) || $depth > 12) {
            return;
        }
        if (isset($node['id'], $node['node_type']) && is_scalar($node['id'])) {
            $out[(int) $node['id']] = ['name' => (string) ($node['name'] ?? ''), 'node_type' => (string) $node['node_type']];
        }
        foreach ($node as $key => $child) {
            if (is_array($child) && (is_int($key) || in_array($key, ['children', 'items', 'data', 'tree'], true))) {
                $this->flattenTree($child, $out, $depth + 1);
            }
        }
    }

    private function as(int $userId): PendingRequest
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('user id must be positive');
        }

        // 身份头 + 平台内部口令（ServiceAuth）
        return Http::timeout($this->timeout)->acceptJson()->withHeaders(ServiceAuth::identity($this->context->id(), $userId));
    }
}
