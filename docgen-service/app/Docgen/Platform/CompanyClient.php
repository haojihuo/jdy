<?php

namespace App\Docgen\Platform;

use App\Docgen\Tenancy\CompanyContext;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * 只读地问平台 company-service。企业号只从 CompanyContext 取（调用方传不进来），用户号不大于 0 直接拒绝。
 * 问不到的一律按「没有权限」算。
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

    /** super_admin / admin / employee */
    public function permissionLevel(int $userId): string
    {
        $companyId = $this->context->id();
        if ($userId <= 0) {
            return 'employee';
        }

        return Cache::remember("docgen:level:{$companyId}:{$userId}", $this->ttl, function () use ($userId): string {
            try {
                $resp = $this->as($userId)->get($this->baseUrl.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
                $level = $resp->successful() ? (string) ($resp->json('permission_level') ?? '') : '';

                return in_array($level, ['super_admin', 'admin', 'employee'], true) ? $level : 'employee';
            } catch (Throwable $e) {
                Log::warning('docgen.company.level_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

                return 'employee';
            }
        });
    }

    /** 这个人对这个栏目的数据权限。不缓存：权限刚收回就要生效。 */
    public function effectiveAccess(int $userId, int $systemId, int $columnId): FormAccess
    {
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return FormAccess::denied();
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish/effective-access");
            if (! $resp->successful() || ! is_array($resp->json())) {
                return FormAccess::denied();
            }

            return FormAccess::fromPayload($resp->json());
        } catch (Throwable $e) {
            Log::warning('docgen.company.access_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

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
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish");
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
            Log::warning('docgen.company.publish_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return null;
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
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/org/internal/platform-users/{$userId}/profile");

            return $resp->successful() && (int) ($resp->json('user_id') ?? 0) === $userId;
        } catch (Throwable $e) {
            Log::warning('docgen.company.member_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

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
     * @return array{id: int, name: string, user_id: int, dept_id: int, dept_name: string}|null
     */
    public function orgMember(int $asUserId, int $orgMemberId): ?array
    {
        if ($asUserId <= 0 || $orgMemberId <= 0) {
            return null;
        }
        try {
            $resp = $this->as($asUserId)->get($this->baseUrl."/api/v1/org/members/{$orgMemberId}");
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
            ];
        } catch (Throwable $e) {
            Log::warning('docgen.company.org_member_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return null;
        }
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
