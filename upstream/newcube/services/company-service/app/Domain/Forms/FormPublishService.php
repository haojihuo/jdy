<?php

namespace App\Domain\Forms;

use App\Domain\Org\MembershipFreezeGuard;
use App\Models\Tenant\AggregateDefinition;
use App\Models\Tenant\DashboardDefinition;
use App\Models\Tenant\FormPublish;
use App\Models\Tenant\FormPublishScope;
use App\Models\Tenant\FormPublishScopeMember;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\SysAppAccessMember;
use App\Models\Tenant\SystemApp;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * 栏目表单发布：主记录 + 数据权限块 + 自定义成员。
 *
 * - member_scope=all：不落成员明细，运行时读 sys_app_access_member
 * - member_scope=custom：落 form_publish_scope_member，且必须 ⊆ 图一该系统访问成员
 */
class FormPublishService
{
    public function __construct(
        private readonly TenantConnectionManager $tenantConnections,
        private readonly AppObjectNames $appObjectNames,
        private readonly MembershipFreezeGuard $membershipFreeze
    ) {}

    /**
     * 当前用户在指定系统下「已发布且授权可见」的栏目 ID 列表（CUBE 运行态）。
     *
     * 规则：
     * - 仅 status=已发布 的 form_publish；
     * - member_scope=all：系统访问成员即可见该栏目；
     * - member_scope=custom：须命中 form_publish_scope_member；
     * - 同一栏目任一权限块命中即可见。
     *
     * @return list<int>
     */
    public function listVisibleColumnIds(int $companyId, int $systemAppId, int $platformUserId): array
    {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertSystemAppExists($systemAppId);

        if ($platformUserId <= 0) {
            return [];
        }

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
            ->first();

        if ($iam === null) {
            return [];
        }

        $iamUserId = (int) $iam->id;

        $inAccess = SysAppAccessMember::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('iam_user_id', $iamUserId)
            ->where('status', 1)
            ->exists();

        if (! $inAccess) {
            return [];
        }

        $publishedIds = FormPublish::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('status', FormPublish::STATUS_PUBLISHED)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if ($publishedIds === []) {
            return [];
        }

        $fromAll = FormPublishScope::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->whereIn('publish_id', $publishedIds)
            ->where('member_scope', FormPublishScope::MEMBER_SCOPE_ALL)
            ->pluck('column_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        $fromCustom = FormPublishScopeMember::query()
            ->where('form_publish_scope_member.company_id', $companyId)
            ->where('form_publish_scope_member.system_app_id', $systemAppId)
            ->where('form_publish_scope_member.iam_user_id', $iamUserId)
            ->whereIn('form_publish_scope_member.publish_id', $publishedIds)
            ->join(
                'form_publish_scope',
                'form_publish_scope.id',
                '=',
                'form_publish_scope_member.scope_id'
            )
            ->pluck('form_publish_scope.column_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        $ids = array_values(array_unique(array_filter(
            array_merge($fromAll, $fromCustom),
            static fn (int $id) => $id > 0
        )));
        sort($ids);

        return $ids;
    }

    /**
     * 解析当前用户对某栏目的有效数据权限（CUBE 实例读写）。
     *
     * 多权限块命中时取最宽：manage_all > manage_dept > manage_own > add_only。
     * 超管由调用方直接按 manage_all 处理，本方法不感知超管。
     *
     * @return array{
     *     data_scope: string|null,
     *     created_by_user_ids: list<int>|null,
     *     can_create: bool,
     *     can_read: bool,
     *     can_mutate: bool
     * }
     */
    public function resolveEffectiveAccess(
        int $companyId,
        int $systemAppId,
        int $columnId,
        int $platformUserId
    ): array {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertSystemAppExists($systemAppId);
        $this->assertColumnExists($systemAppId, $columnId);

        $deny = [
            'data_scope' => null,
            'created_by_user_ids' => [],
            'can_create' => false,
            'can_read' => false,
            'can_mutate' => false,
        ];

        if ($platformUserId <= 0) {
            return $deny;
        }

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
            ->first();

        if ($iam === null) {
            return $deny;
        }

        $iamUserId = (int) $iam->id;

        $inAccess = SysAppAccessMember::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('iam_user_id', $iamUserId)
            ->where('status', 1)
            ->exists();

        if (! $inAccess) {
            return $deny;
        }

        /** @var FormPublish|null $publish */
        $publish = FormPublish::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->where('status', FormPublish::STATUS_PUBLISHED)
            ->first();

        if ($publish === null) {
            return $deny;
        }

        $scopes = FormPublishScope::query()
            ->where('publish_id', (int) $publish->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $matched = [];
        foreach ($scopes as $scope) {
            $memberScope = (string) $scope->member_scope;
            if ($memberScope === FormPublishScope::MEMBER_SCOPE_ALL) {
                $matched[] = (string) $scope->data_scope;
                continue;
            }
            if ($memberScope === FormPublishScope::MEMBER_SCOPE_CUSTOM) {
                $hit = FormPublishScopeMember::query()
                    ->where('scope_id', (int) $scope->id)
                    ->where('iam_user_id', $iamUserId)
                    ->exists();
                if ($hit) {
                    $matched[] = (string) $scope->data_scope;
                }
            }
        }

        if ($matched === []) {
            return $deny;
        }

        $rank = [
            FormPublishScope::DATA_SCOPE_ADD_ONLY => 1,
            FormPublishScope::DATA_SCOPE_MANAGE_OWN => 2,
            FormPublishScope::DATA_SCOPE_MANAGE_DEPT => 3,
            FormPublishScope::DATA_SCOPE_MANAGE_ALL => 4,
        ];

        $best = FormPublishScope::DATA_SCOPE_ADD_ONLY;
        $bestRank = 0;
        foreach ($matched as $ds) {
            $r = $rank[$ds] ?? 0;
            if ($r > $bestRank) {
                $bestRank = $r;
                $best = $ds;
            }
        }

        if ($best === FormPublishScope::DATA_SCOPE_MANAGE_ALL) {
            return [
                'data_scope' => $best,
                'created_by_user_ids' => null,
                'can_create' => true,
                'can_read' => true,
                'can_mutate' => true,
            ];
        }

        if ($best === FormPublishScope::DATA_SCOPE_MANAGE_DEPT) {
            $deptId = $iam->primary_dept_id !== null ? (int) $iam->primary_dept_id : 0;
            if ($deptId <= 0) {
                // 无主部门时降级为本人
                return [
                    'data_scope' => FormPublishScope::DATA_SCOPE_MANAGE_OWN,
                    'created_by_user_ids' => [$platformUserId],
                    'can_create' => true,
                    'can_read' => true,
                    'can_mutate' => true,
                ];
            }

            $peerIds = IamUser::query()
                ->where('company_id', $companyId)
                ->where('primary_dept_id', $deptId)
                ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            if ($peerIds === []) {
                $peerIds = [$platformUserId];
            }

            return [
                'data_scope' => $best,
                'created_by_user_ids' => $peerIds,
                'can_create' => true,
                'can_read' => true,
                'can_mutate' => true,
            ];
        }

        if ($best === FormPublishScope::DATA_SCOPE_MANAGE_OWN) {
            return [
                'data_scope' => $best,
                'created_by_user_ids' => [$platformUserId],
                'can_create' => true,
                'can_read' => true,
                'can_mutate' => true,
            ];
        }

        // add_only：可新增；可读本人数据；不可改删
        return [
            'data_scope' => FormPublishScope::DATA_SCOPE_ADD_ONLY,
            'created_by_user_ids' => [$platformUserId],
            'can_create' => true,
            'can_read' => true,
            'can_mutate' => false,
        ];
    }

    /**
     * 查询某栏目当前发布配置；未发布返回 null。
     *
     * @return array{
     *     id: int,
     *     company_id: int,
     *     system_app_id: int,
     *     column_id: int,
     *     definition_id: int|null,
     *     form_key: string|null,
     *     status: int,
     *     version: int,
     *     published_by: int|null,
     *     published_at: string|null,
     *     scopes: list<array{
     *         name: string|null,
     *         id: int,
     *         data_scope: string,
     *         member_scope: string,
     *         sort_order: int,
     *         iam_user_ids: list<int>
     *     }>
     * }|null
     */
    public function get(int $companyId, int $systemAppId, int $columnId): ?array
    {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertSystemAppExists($systemAppId);
        $this->assertColumnExists($systemAppId, $columnId);

        /** @var FormPublish|null $publish */
        $publish = FormPublish::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->first();

        if ($publish === null) {
            return null;
        }

        return $this->toArray($publish);
    }

    /**
     * 尚未发布时的空配置（GET 200 回显用）。
     *
     * @return array{
     *     id: null,
     *     system_app_id: int,
     *     column_id: int,
     *     definition_id: null,
     *     form_key: null,
     *     status: int,
     *     version: int,
     *     published_by: null,
     *     published_at: null,
     *     scopes: list<never>
     * }
     */
    public function unpublishedDraft(int $systemAppId, int $columnId): array
    {
        return [
            'id' => null,
            'system_app_id' => $systemAppId,
            'column_id' => $columnId,
            'definition_id' => null,
            'form_key' => null,
            'status' => FormPublish::STATUS_OFFLINE,
            'version' => 0,
            'published_by' => null,
            'published_at' => null,
            'scopes' => [],
        ];
    }

    /**
     * 保存发布配置（upsert 主表 + 全量替换 scope/member）。
     *
     * @param  array{
     *     definition_id?: int|null,
     *     form_key?: string|null,
     *     scopes: list<array{
     *         name?: string|null,
     *         data_scope: string,
     *         member_scope: string,
     *         iam_user_ids?: list<int|string>,
     *         sort_order?: int
     *     }>
     * }  $payload
     * @return array<string, mixed>
     */
    public function save(
        int $companyId,
        int $systemAppId,
        int $columnId,
        array $payload,
        ?int $publishedByPlatformUserId = null
    ): array {
        $this->tenantConnections->configureMysql($companyId);
        $this->assertSystemAppExists($systemAppId);
        $this->assertColumnExists($systemAppId, $columnId);

        $scopes = $this->normalizeAndValidateScopes(
            $companyId,
            $systemAppId,
            $payload['scopes'] ?? null
        );

        $definitionId = $this->resolveDefinitionId($payload);
        $definitionSent = array_key_exists('definition_id', $payload); // jdy2-aggpub

        $formKey = array_key_exists('form_key', $payload)
            ? (is_string($payload['form_key']) ? trim($payload['form_key']) : null)
            : null;
        if ($formKey === '') {
            $formKey = null;
        }
        if ($formKey !== null && mb_strlen($formKey) > 64) {
            throw new InvalidArgumentException('form_key too long');
        }

        $publishedBy = $this->resolvePublishedBy($companyId, $publishedByPlatformUserId);

        $publishId = (int) DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(
            function () use ($companyId, $systemAppId, $columnId, $scopes, $definitionId, $definitionSent, $formKey, $publishedBy) {
                if ($definitionId !== null) {
                    $this->assertDefinitionBelongsToColumn(
                        $systemAppId,
                        $columnId,
                        $definitionId,
                        $this->columnNodeType($systemAppId, $columnId)
                    );
                } elseif (! $definitionSent && $this->columnNodeType($systemAppId, $columnId) === SystemColumn::TYPE_AGGREGATE) {
                    // jdy2-aggpub：发布弹窗发布聚合页时不带编号，以前存成空，员工一直看到「尚未发布」。这里钉住此刻最新保存的一版。
                    // 明着传 null 照旧清空；表单的空编号表示跟着最新版走，不动；看板自己会带编号，不动。
                    $definitionId = $this->latestAggregateDefinitionId($systemAppId, $columnId);
                }

                /** @var FormPublish|null $existing */
                $existing = FormPublish::query()
                    ->where('company_id', $companyId)
                    ->where('system_app_id', $systemAppId)
                    ->where('column_id', $columnId)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null) {
                    $existing = FormPublish::query()->create([
                        'company_id' => $companyId,
                        'system_app_id' => $systemAppId,
                        'column_id' => $columnId,
                        'definition_id' => $definitionId,
                        'form_key' => $formKey,
                        'status' => FormPublish::STATUS_PUBLISHED,
                        'version' => 1,
                        'published_by' => $publishedBy,
                        'published_at' => now(),
                    ]);
                } else {
                    $existing->definition_id = $definitionId;
                    $existing->form_key = $formKey;
                    $existing->status = FormPublish::STATUS_PUBLISHED;
                    $existing->version = (int) $existing->version + 1;
                    $existing->published_by = $publishedBy;
                    $existing->published_at = now();
                    $existing->save();
                }

                $publishId = (int) $existing->id;

                FormPublishScopeMember::query()
                    ->where('publish_id', $publishId)
                    ->delete();
                FormPublishScope::query()
                    ->where('publish_id', $publishId)
                    ->delete();

                foreach ($scopes as $index => $scope) {
                    $scopeRow = FormPublishScope::query()->create([
                        'company_id' => $companyId,
                        'publish_id' => $publishId,
                        'system_app_id' => $systemAppId,
                        'column_id' => $columnId,
                        'data_scope' => $scope['data_scope'],
                        'name' => $scope['name'],
                        'member_scope' => $scope['member_scope'],
                        'sort_order' => $scope['sort_order'] ?? $index,
                    ]);

                    if ($scope['member_scope'] === FormPublishScope::MEMBER_SCOPE_CUSTOM) {
                        foreach ($scope['iam_user_ids'] as $iamUserId) {
                            FormPublishScopeMember::query()->create([
                                'company_id' => $companyId,
                                'scope_id' => (int) $scopeRow->id,
                                'publish_id' => $publishId,
                                'system_app_id' => $systemAppId,
                                'iam_user_id' => $iamUserId,
                            ]);
                        }
                    }
                }

                return $publishId;
            }
        );

        /** @var FormPublish $publish */
        $publish = FormPublish::query()->whereKey($publishId)->firstOrFail();

        return $this->toArray($publish);
    }

    /**
     * @param  mixed  $rawScopes
     * @return list<array{name: string|null, data_scope: string, member_scope: string, iam_user_ids: list<int>, sort_order: int}>
     */
    private function normalizeAndValidateScopes(int $companyId, int $systemAppId, mixed $rawScopes): array
    {
        if (! is_array($rawScopes) || $rawScopes === []) {
            throw new InvalidArgumentException('scopes is required and must be a non-empty array');
        }

        $normalized = [];
        $seenDataScopes = [];

        foreach (array_values($rawScopes) as $index => $item) {
            if (! is_array($item)) {
                throw new InvalidArgumentException("scopes[{$index}] must be an object");
            }

            $dataScope = isset($item['data_scope']) && is_string($item['data_scope'])
                ? trim($item['data_scope'])
                : '';
            if (! in_array($dataScope, FormPublishScope::DATA_SCOPES, true)) {
                throw new InvalidArgumentException("scopes[{$index}].data_scope is invalid");
            }
            if (isset($seenDataScopes[$dataScope])) {
                throw new InvalidArgumentException("scopes[{$index}].data_scope duplicated: {$dataScope}");
            }
            $seenDataScopes[$dataScope] = true;

            $memberScope = isset($item['member_scope']) && is_string($item['member_scope'])
                ? trim($item['member_scope'])
                : '';
            if (! in_array($memberScope, FormPublishScope::MEMBER_SCOPES, true)) {
                throw new InvalidArgumentException("scopes[{$index}].member_scope is invalid");
            }

            $sortOrder = isset($item['sort_order']) ? (int) $item['sort_order'] : $index;

            $name = $item['name'] ?? null;
            if ($name !== null && (! is_string($name) || mb_strlen($name) > 100)) {
                throw new InvalidArgumentException("scopes[{$index}].name must be a string of at most 100 characters");
            }
            $name = $name !== null ? trim($name) : null;
            if ($name === '') {
                $name = null;
            }

            $iamUserIds = [];
            if ($memberScope === FormPublishScope::MEMBER_SCOPE_CUSTOM) {
                $rawIds = $item['iam_user_ids'] ?? null;
                if (! is_array($rawIds) || $rawIds === []) {
                    throw new InvalidArgumentException(
                        "scopes[{$index}].iam_user_ids is required when member_scope=custom"
                    );
                }
                $iamUserIds = array_values(array_unique(array_filter(
                    array_map(static fn ($id) => (int) $id, $rawIds),
                    static fn (int $id) => $id > 0
                )));
                if ($iamUserIds === []) {
                    throw new InvalidArgumentException(
                        "scopes[{$index}].iam_user_ids is required when member_scope=custom"
                    );
                }
                $this->assertMembersInSystemAccess($companyId, $systemAppId, $iamUserIds, $index);
                $this->membershipFreeze->assertNoneFrozen($companyId, $iamUserIds);
            }

            $normalized[] = [
                'name' => $name,
                'data_scope' => $dataScope,
                'member_scope' => $memberScope,
                'iam_user_ids' => $iamUserIds,
                'sort_order' => $sortOrder,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<int>  $iamUserIds
     */
    private function assertMembersInSystemAccess(
        int $companyId,
        int $systemAppId,
        array $iamUserIds,
        int $scopeIndex
    ): void {
        $allowed = SysAppAccessMember::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('status', 1)
            ->whereIn('iam_user_id', $iamUserIds)
            ->pluck('iam_user_id')
            ->map(static fn ($id) => (int) $id)
            ->all();
        $allowedSet = array_fill_keys($allowed, true);

        foreach ($iamUserIds as $iamUserId) {
            if (! isset($allowedSet[$iamUserId])) {
                throw new InvalidArgumentException(
                    "scopes[{$scopeIndex}].iam_user_id {$iamUserId} is not in system access members"
                );
            }
        }
    }

    private function resolvePublishedBy(int $companyId, ?int $platformUserId): ?int
    {
        if ($platformUserId === null || $platformUserId <= 0) {
            return null;
        }

        $operator = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $platformUserId)
            ->first();

        return $operator ? (int) $operator->id : $platformUserId;
    }

    private function assertSystemAppExists(int $systemAppId): void
    {
        if (! SystemApp::query()->whereKey($systemAppId)->exists()) {
            throw new InvalidArgumentException('system_app_id not found');
        }
    }

    /**
     * 校验栏目属于指定系统。须与 SystemColumnService 一致：应用隔离开启时查 system_{appId}_columns。
     */
    private function assertColumnExists(int $systemAppId, int $columnId): void
    {
        $model = new SystemColumn;
        if ($this->appObjectNames->appDbEnabled()) {
            if ($systemAppId <= 0) {
                throw new InvalidArgumentException('system_app_id is required when per-app isolation is enabled');
            }
            $model->setTable($this->appObjectNames->columns($systemAppId));
        }

        $exists = $model->newQuery()
            ->whereKey($columnId)
            ->where('system_app_id', $systemAppId)
            ->exists();
        if (! $exists) {
            throw new InvalidArgumentException('column_id not found in system');
        }
    }

    /**
     * 字段缺失或 null 保持原行为。有值时必须是正整数，或没有前导零的数字字符串。
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveDefinitionId(array $payload): ?int
    {
        if (! array_key_exists('definition_id', $payload)) {
            return null;
        }

        $raw = $payload['definition_id'];
        if ($raw === null) {
            return null;
        }
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^[1-9][0-9]*$/', $raw) === 1) {
            return (int) $raw;
        }

        throw new InvalidArgumentException('定义不属于当前栏目');
    }

    private function columnNodeType(int $systemAppId, int $columnId): string
    {
        $model = new SystemColumn;
        if ($this->appObjectNames->appDbEnabled()) {
            if ($systemAppId <= 0) {
                throw new InvalidArgumentException('system_app_id is required when per-app isolation is enabled');
            }
            $model->setTable($this->appObjectNames->columns($systemAppId));
        }

        $column = $model->newQuery()
            ->whereKey($columnId)
            ->where('system_app_id', $systemAppId)
            ->first();
        if ($column === null) {
            throw new InvalidArgumentException('column_id not found in system');
        }

        return (string) $column->node_type;
    }

    /**
     * 只在当前租户连接上核对定义。找不到、其他应用、其他栏目和不能绑定的栏目类型使用同一句错误。
     */
    private function assertDefinitionBelongsToColumn(
        int $systemAppId,
        int $columnId,
        int $definitionId,
        string $nodeType
    ): void {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $found = match ($nodeType) {
            SystemColumn::TYPE_FORM, SystemColumn::TYPE_FLOW_FORM => $this->formDefinitionExists(
                $conn,
                $systemAppId,
                $columnId,
                $definitionId
            ),
            SystemColumn::TYPE_DASHBOARD => $this->scopedDefinitionExists(
                $conn,
                (new DashboardDefinition)->getTable(),
                $systemAppId,
                $columnId,
                $definitionId
            ),
            SystemColumn::TYPE_AGGREGATE => $this->scopedDefinitionExists(
                $conn,
                (new AggregateDefinition)->getTable(),
                $systemAppId,
                $columnId,
                $definitionId
            ),
            default => false,
        };

        if (! $found) {
            throw new InvalidArgumentException('定义不属于当前栏目');
        }
    }

    /** jdy2-aggpub：聚合页最新保存的一版（口径同 AggregateDefinitionService::getLatest）；一版都没存过返回 null */
    private function latestAggregateDefinitionId(int $systemAppId, int $columnId): ?int
    {
        $id = AggregateDefinition::query()
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function formDefinitionExists(string $conn, int $systemAppId, int $columnId, int $definitionId): bool
    {
        $table = $this->appObjectNames->formDefinitions($systemAppId);
        if (! Schema::connection($conn)->hasTable($table)) {
            return false;
        }

        $row = DB::connection($conn)->table($table)
            ->where('id', $definitionId)
            ->where('system_id', $systemAppId)
            ->where('column_id', $columnId)
            ->lockForUpdate()
            ->first();

        return $row !== null;
    }

    private function scopedDefinitionExists(
        string $conn,
        string $table,
        int $systemAppId,
        int $columnId,
        int $definitionId
    ): bool {
        if (! Schema::connection($conn)->hasTable($table)) {
            return false;
        }

        $row = DB::connection($conn)->table($table)
            ->where('id', $definitionId)
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->lockForUpdate()
            ->first();

        return $row !== null;
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(FormPublish $publish): array
    {
        $scopes = FormPublishScope::query()
            ->where('publish_id', $publish->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $membersByScope = FormPublishScopeMember::query()
            ->where('publish_id', $publish->id)
            ->orderBy('id')
            ->get()
            ->groupBy(static fn (FormPublishScopeMember $row) => (int) $row->scope_id);

        $scopeOut = [];
        foreach ($scopes as $scope) {
            $scopeId = (int) $scope->id;
            $ids = [];
            if ($scope->member_scope === FormPublishScope::MEMBER_SCOPE_CUSTOM) {
                $ids = ($membersByScope->get($scopeId) ?? collect())
                    ->pluck('iam_user_id')
                    ->map(static fn ($id) => (int) $id)
                    ->values()
                    ->all();
            }
            $scopeOut[] = [
                'id' => $scopeId,
                'name' => $scope->name,
                'data_scope' => (string) $scope->data_scope,
                'member_scope' => (string) $scope->member_scope,
                'sort_order' => (int) $scope->sort_order,
                'iam_user_ids' => $ids,
            ];
        }

        return [
            'id' => (int) $publish->id,
            'company_id' => (int) $publish->company_id,
            'system_app_id' => (int) $publish->system_app_id,
            'column_id' => (int) $publish->column_id,
            'definition_id' => $publish->definition_id !== null ? (int) $publish->definition_id : null,
            'form_key' => $publish->form_key !== null ? (string) $publish->form_key : null,
            'status' => (int) $publish->status,
            'version' => (int) $publish->version,
            'published_by' => $publish->published_by !== null ? (int) $publish->published_by : null,
            'published_at' => $publish->published_at?->toIso8601String(),
            'scopes' => $scopeOut,
        ];
    }
}
