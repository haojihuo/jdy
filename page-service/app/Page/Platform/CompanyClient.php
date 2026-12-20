<?php

namespace App\Page\Platform;

use App\Page\Tenancy\CompanyContext;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * 只读地问平台 company-service。企业号只从 CompanyContext 取（调用方传不进来），用户号不大于 0 直接拒绝。
 * 问不到的一律按「没有权限 / 没有」算。用的都是上游现成的接口，没有往 company-service 加入口。
 */
class CompanyClient
{
    public const NODE_TYPE = 'custom_page';

    public function __construct(
        private readonly CompanyContext $context,
        private readonly string $baseUrl,
        private readonly int $ttl,
        private readonly int $timeout,
    ) {}

    /** super_admin / admin / employee */
    public function permissionLevel(int $userId): string
    {
        $companyId = $this->context->id();
        if ($userId <= 0) {
            return 'employee';
        }

        return Cache::remember("page:level:{$companyId}:{$userId}", $this->ttl, function () use ($userId): string {
            try {
                $resp = $this->as($userId)->get($this->baseUrl.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
                $level = $resp->successful() ? (string) ($resp->json('permission_level') ?? '') : '';

                return in_array($level, ['super_admin', 'admin', 'employee'], true) ? $level : 'employee';
            } catch (Throwable $e) {
                Log::warning('page.company.level_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

                return 'employee';
            }
        });
    }

    /**
     * R1：「管理员权限配置 → 基础设置 → AI 应用权限 → 自定义页面」。超级管理员天然有；管理员要勾这一项；员工没有。
     * 和 permissionLevel 同一个接口（perm_keys 只列勾了的项）。问不到按没有算。
     */
    public function canUseCustomPage(int $userId): bool
    {
        $companyId = $this->context->id();
        if ($userId <= 0) {
            return false;
        }

        return Cache::remember("page:apperm:{$companyId}:{$userId}", $this->ttl, function () use ($userId): string {
            try {
                $resp = $this->as($userId)->get($this->baseUrl.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
                if (! $resp->successful()) {
                    return 'n';
                }
                if ($resp->json('permission_level') === 'super_admin') {
                    return 'y';
                }
                $keys = $resp->json('perm_keys');

                return $resp->json('permission_level') === 'admin' && is_array($keys) && in_array('customPage', $keys, true) ? 'y' : 'n';
            } catch (Throwable $e) {
                Log::warning('page.company.app_perm_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

                return 'n';
            }
        }) === 'y';
    }

    /**
     * 这个人能不能打开这个栏目（栏目发布时选的人里有没有他；超级管理员都能）。
     * 上游 FormPublishController::effectiveAccess：要先能进这个系统，栏目要在、没删，再看发布范围。
     * 这里不缓存，缓存在 AccessGate 里（很短）。问不到按不能算。
     */
    public function canOpen(int $userId, int $systemId, int $columnId): bool
    {
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return false;
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish/effective-access");

            return $resp->successful() && $resp->json('can_read') === true;
        } catch (Throwable $e) {
            Log::warning('page.company.access_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * 这个人有没有这个系统的设计权限（上游 FormPublishController::show 先过 authorizeDesignable，没有回 403）。
     * 问不到按没有算。
     */
    public function canDesign(int $userId, int $systemId, int $columnId): bool
    {
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return false;
        }
        try {
            return $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish")->successful();
        } catch (Throwable $e) {
            Log::warning('page.company.design_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** 这个人有没有「表单设计器维护/发布」权限（保存、发布表单和看板要的同一个权限；超级管理员天然有）。问不到按没有算。 */
    public function canMaintain(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl.'/api/v1/form-designer/maintain-access');

            return $resp->successful() && $resp->json('access') === 'edit';
        } catch (Throwable $e) {
            Log::warning('page.company.maintain_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * 这个人对一张表单的数据权限，和数据管理页、看板同一个来源（effective-access）。creators 为 null 表示不限。
     * 明确没有权限回 can_read = false；问不到回 null（不能让「查不到」看起来像「没权限」，也不能放行）。只记很短的时间。
     *
     * @return array{can_read: bool, creators: list<int>|null, data_scope: string}|null
     */
    public function formAccess(int $userId, int $systemId, int $columnId): ?array
    {
        $none = ['can_read' => false, 'creators' => [], 'data_scope' => ''];
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $none;
        }
        $ttl = (int) config('page.access_cache_seconds');
        $key = 'page:formacc:'.$this->context->id().":{$userId}:{$systemId}:{$columnId}";
        $cached = $ttl > 0 ? Cache::get($key) : null;
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish/effective-access");
        } catch (Throwable $e) {
            Log::warning('page.company.form_access_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return null;
        }
        $data = $resp->json();
        if (in_array($resp->status(), [403, 404], true)) {
            $out = $none;
        } elseif (! $resp->successful() || ! is_array($data)) {
            return null;
        } elseif (! empty($data['is_super_admin'])) {
            $out = ['can_read' => true, 'creators' => null, 'data_scope' => 'manage_all'];
        } elseif (empty($data['can_read'])) {
            $out = $none;
        } else {
            $scope = is_string($data['data_scope'] ?? null) ? $data['data_scope'] : '';
            $ids = $data['created_by_user_ids'] ?? null;
            $out = ['can_read' => true, 'data_scope' => $scope, 'creators' => $scope === 'manage_all' && $ids === null
                ? null
                : array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : []), static fn (int $id): bool => $id > 0)))];
        }
        if ($ttl > 0) {
            Cache::put($key, $out, $ttl);
        }

        return $out;
    }

    /**
     * 栏目现在发布的是哪一版表单定义。要用有设计权限的人的身份问。没发布、没权限、问不到都返回 null。
     */
    public function publishedDefinitionId(int $userId, int $systemId, int $columnId): ?int
    {
        return $this->publishState($userId, $systemId, $columnId)['definition_id'];
    }

    /**
     * 同上，另外说明拿不到的原因，好给用户一句对的提示（RT3 R1：以前都说成「没发布或没权限」）。
     * problem：forbidden 没有设计权限；unpublished 还没发布；no_definition 发布了但找不到表单版本；unavailable 问不到。
     *
     * 从栏目页点「发布表单」时，发布记录里不写表单版本号（definition_id 是空的），只有仪表盘会钉版本。
     * 这种情况和 docgen、官网一样，取这个栏目最新保存的那一版，也就是平台填单页用的那一版；只读，不回写发布记录。
     *
     * @return array{definition_id: ?int, problem: ?string}
     */
    public function publishState(int $userId, int $systemId, int $columnId): array
    {
        $fail = static fn (string $why): array => ['definition_id' => null, 'problem' => $why];
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $fail('unavailable');
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns/{$columnId}/publish");
            if (in_array($resp->status(), [401, 403], true)) {
                return $fail('forbidden');
            }
            if (! $resp->successful()) {
                return $fail('unavailable');
            }
            if ($resp->json('id') === null) {
                return $fail('unpublished');
            }
            $id = (int) ($resp->json('definition_id') ?? 0);
            if ($id <= 0) {
                $id = (int) (app(FormsClient::class)->latestDefinitionId($systemId, $columnId) ?? 0); // jdy2-rt3: unpinned publish
            }

            return $id > 0 ? ['definition_id' => $id, 'problem' => null] : $fail('no_definition');
        } catch (Throwable $e) {
            Log::warning('page.company.publish_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return $fail('unavailable');
        }
    }

    /**
     * 一个系统里的全部栏目：[栏目号 => ['name' => 名称, 'node_type' => 类型]]（上游 SystemColumnsController::index，
     * 按企业的库查，别的企业的系统号查不到东西）。取不到返回 null。
     *
     * @return array<int, array{name: string, node_type: string}>|null
     */
    public function columns(int $userId, int $systemId): ?array
    {
        if ($userId <= 0 || $systemId <= 0) {
            return null;
        }
        try {
            $resp = $this->as($userId)->get($this->baseUrl."/api/v1/system-apps/{$systemId}/columns");
            if (! $resp->successful() || ! is_array($resp->json())) {
                return null;
            }
            $out = [];
            foreach ($resp->json() as $row) {
                if (is_array($row) && isset($row['id'], $row['node_type']) && (int) ($row['system_app_id'] ?? $systemId) === $systemId) {
                    $out[(int) $row['id']] = ['name' => (string) ($row['name'] ?? ''), 'node_type' => (string) $row['node_type']];
                }
            }

            return $out;
        } catch (Throwable $e) {
            Log::warning('page.company.columns_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * 正在看页面的这个人：平台用户号、组织成员号、姓名、主部门。
     *
     * 表单成员字段里存的是组织成员号（iam_user.id），不是平台用户号，「当前访问者」的条件要拿成员号去比。
     * 上游没有「按平台用户号查成员」的接口：先问姓名（platform-users/{id}/profile），再拿姓名去成员列表里搜，
     * 认 user_id 对得上的那一条。认不出来时 member_id 是 0，带「当前访问者」条件的数据源就一条都不给。
     *
     * @return array{user_id: int, member_id: int, name: string, dept_id: int, dept_name: string}
     */
    public function viewer(int $userId): array
    {
        $companyId = $this->context->id();
        $empty = ['user_id' => max(0, $userId), 'member_id' => 0, 'name' => '', 'dept_id' => 0, 'dept_name' => ''];
        if ($userId <= 0) {
            return $empty;
        }
        $key = "page:viewer:{$companyId}:{$userId}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $profile = $this->as($userId)->get($this->baseUrl."/api/v1/org/internal/platform-users/{$userId}/profile");
            if (! $profile->successful() || (int) ($profile->json('user_id') ?? 0) !== $userId) {
                return $empty;
            }
            $name = trim((string) ($profile->json('display_name') ?? ''));
            $viewer = ['user_id' => $userId, 'member_id' => 0, 'name' => $name, 'dept_id' => 0, 'dept_name' => ''];
            // 先按姓名搜（重名的人不会多），搜不到再不带关键字翻几页
            $member = $name !== '' ? $this->findMember($userId, ['keyword' => $name], 3) : null;
            $member ??= $this->findMember($userId, [], 10);
            if ($member !== null) {
                $viewer['member_id'] = (int) $member['id'];
                $viewer['dept_id'] = (int) ($member['primary_dept_id'] ?? 0);
                $viewer['dept_name'] = trim((string) ($member['primary_department_name'] ?? ''));
                if (trim((string) ($member['display_name'] ?? '')) !== '') {
                    $viewer['name'] = trim((string) $member['display_name']);
                }
                // 认出来了才记：没认出来的下次再问（可能是刚加的成员）
                Cache::put($key, $viewer, max(60, $this->ttl * 5));
            }

            return $viewer;
        } catch (Throwable $e) {
            Log::warning('page.company.viewer_failed', ['company_id' => $this->context->id(), 'error' => $e->getMessage()]);

            return $empty;
        }
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>|null
     */
    private function findMember(int $userId, array $query, int $maxPages): ?array
    {
        for ($page = 1; $page <= $maxPages; $page++) {
            $resp = $this->as($userId)->get($this->baseUrl.'/api/v1/org/members', $query + ['page' => $page, 'page_size' => 100]);
            $items = $resp->successful() ? $resp->json('items') : null;
            if (! is_array($items) || $items === []) {
                return null;
            }
            foreach ($items as $item) {
                if (is_array($item) && (int) ($item['user_id'] ?? 0) === $userId && (int) ($item['id'] ?? 0) > 0) {
                    return $item;
                }
            }
            if (count($items) < 100) {
                return null;
            }
        }

        return null;
    }

    private function as(int $userId): PendingRequest
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('user id must be positive');
        }

        return Http::timeout($this->timeout)->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $this->context->id(),
            'X-User-Id' => (string) $userId,
        ]);
    }
}
