<?php

namespace App\Bridge;

use Illuminate\Support\Facades\Log;
use App\Models\BridgeDeptMap;
use App\Models\BridgeMemberMap;
use App\Models\BridgeTenant;
use App\Models\BridgeTenantPlan;

/**
 * 组织单向同步：普惠智巡（主数据）→ 津点云企业（company-service /org/*）。
 *
 *  - 部门：以 yh_dept_id 为键记 bridge_dept_map；新增 → 建、改名 / 移动 → 更新、缺失 → 能删则删，删不掉标 orphan。
 *    普惠智巡机构只有一个顶层部门时，把它合并到津点云企业根部门（机构 = 企业，不多套一层）。
 *  - 成员：userId 为空（待入职）跳过；ACTIVE → upsert 并确保在企业内；其它状态 → 移出企业 / 冻结（BRIDGE_LEAVE_ACTION）。
 *    身份按 roleMap；pin_identity=1 的成员不改身份；企业创建者永不被桥移出 / 降级。
 *  - 每条成员 / 部门独立 try：业务失败记入 report.failed（整单 409），上游 5xx / 连不上直接抛 503 让对方重试。
 */
final class OrgSyncService
{
    /** 本次 syncMembers 的席位状态（契约 v1.2 §4.5；null = 不限） */
    private ?int $seats = null;

    private ?int $seatsUsed = null;

    public function __construct(
        private readonly CompanyClient $company,
        private readonly TenantResolver $tenants,
        private readonly RoleMapper $roles,
        private readonly string $leaveAction,
        private readonly bool $mergeRoot = true,
        private readonly ?UsersClient $users = null,
    ) {}

    // =============================================================== 部门

    /**
     * @param  list<array<string, mixed>>  $depts  普惠智巡部门（平铺或嵌套）
     */
    public function syncDepts(BridgeTenant $tenant, array $depts, bool $prune, ?SyncReport $report = null): SyncReport
    {
        $report ??= new SyncReport;
        $companyId = (int) $tenant->company_id;
        $nodes = $this->normalizeDepts($depts);
        if ($nodes === []) {
            return $report;
        }
        $operator = $this->tenants->operatorId($tenant);
        $flat = CompanyClient::flattenDepts($this->company->deptTree($companyId));
        $root = $this->tenants->rootDeptId($tenant, $flat);

        /** @var array<string, BridgeDeptMap> $maps */
        $maps = BridgeDeptMap::query()->where('company_id', $companyId)->get()->keyBy('yh_dept_id')->all();

        // 顶层只有一个 → 合并到根
        $topIds = array_keys(array_filter($nodes, static fn (array $n): bool => $n['parentId'] === null));
        $mergedTop = ($this->mergeRoot && count($topIds) === 1) ? (string) $topIds[0] : null;

        $resolved = [];   // yh id → jdy id
        $pending = $nodes;
        $passes = 0;
        while ($pending !== [] && $passes <= count($nodes) + 1) {
            $passes++;
            foreach ($pending as $yhId => $n) {
                $pid = $n['parentId'];
                $parentReady = $pid === null || isset($resolved[$pid]) || ! isset($nodes[$pid]);
                if (! $parentReady) {
                    continue;
                }
                unset($pending[$yhId]);
                if (! $n['active']) {
                    // 停用的部门按“缺失”处理（走 prune）
                    continue;
                }
                try {
                    if ($mergedTop !== null && $yhId === $mergedTop) {
                        $jdy = $root;
                        $this->upsertDeptMap($maps, $companyId, $yhId, $jdy, $n);
                    } else {
                        $parentJdy = $pid === null ? $root : ($resolved[$pid] ?? $root);
                        $jdy = $this->syncOneDept($companyId, $operator, $n, $parentJdy, $flat, $maps, $report);
                    }
                    $resolved[$yhId] = $jdy;
                    $report->deptIds[$yhId] = $jdy;
                } catch (BridgeException $e) {
                    if ($e->status >= 500) {
                        throw $e;
                    }
                    $report->failDept($yhId, $e->getMessage(), $e->errorCode);
                    $resolved[$yhId] = $root;   // 子部门别卡住，挂到根
                }
            }
        }
        foreach ($pending as $yhId => $n) {
            $report->failDept((string) $yhId, '上级部门形成环或无法解析');
        }

        if ($prune) {
            $seen = array_fill_keys(array_map('strval', array_keys(array_filter($nodes, static fn (array $n): bool => $n['active']))), true);
            foreach ($maps as $yhId => $map) {
                if (isset($seen[(string) $yhId]) || $map->status !== 'active') {
                    continue;
                }
                $jdyId = (int) $map->jdy_dept_id;
                if ($jdyId === $root) {
                    $map->delete();

                    continue;
                }
                if (! isset($flat[$jdyId])) {
                    $map->delete();

                    continue;
                }
                try {
                    if ($this->company->deleteDept($companyId, $operator, $jdyId)) {
                        $map->delete();
                        $report->bump('depts_deleted');
                    } else {
                        $map->status = 'orphan';
                        $map->save();
                        $report->bump('depts_orphaned');
                        $report->warn("部门「{$map->name}」在普惠智巡已不存在，但津点云里还有成员 / 子部门，未删除（已标记 orphan）");
                    }
                } catch (BridgeException $e) {
                    if ($e->status >= 500) {
                        throw $e;
                    }
                    $report->warn("删除部门「{$map->name}」失败：{$e->getMessage()}");
                }
            }
        }

        return $report;
    }

    /**
     * @param  array<int, array<string, mixed>>  $flat  津点云部门（按 id）
     * @param  array<string, BridgeDeptMap>  $maps
     */
    private function syncOneDept(int $companyId, int $operator, array $n, int $parentJdy, array &$flat, array &$maps, SyncReport $report): int
    {
        $yhId = $n['id'];
        $map = $maps[$yhId] ?? null;
        $existing = $map !== null && isset($flat[(int) $map->jdy_dept_id]) ? $flat[(int) $map->jdy_dept_id] : null;

        if ($existing === null) {
            // 先看同名兄弟（上游兄弟同名会 409）
            foreach ($flat as $d) {
                if ((int) ($d['parent_id'] ?? 0) === $parentJdy && (string) $d['name'] === $n['name']) {
                    $existing = $d;
                    break;
                }
            }
        }

        if ($existing === null) {
            $created = $this->company->createDept($companyId, $operator, $parentJdy, $n['name'], $n['sort']);
            $jdy = (int) ($created['id'] ?? 0);
            if ($jdy <= 0) {
                throw new BridgeException('DEPT_CREATE_FAILED', '创建部门后没有拿到 id', 409);
            }
            $flat[$jdy] = ['id' => $jdy, 'parent_id' => $parentJdy, 'name' => $n['name'], 'sort_order' => $n['sort']];
            $report->bump('depts_created');
        } else {
            $jdy = (int) $existing['id'];
            $changed = false;
            $patch = [];
            if ((string) $existing['name'] !== $n['name'] && $existing['parent_id'] !== null) {
                $patch['name'] = $n['name'];
            }
            if ($n['sort'] > 0 && (int) ($existing['sort_order'] ?? 0) !== $n['sort']) {
                $patch['sort_order'] = $n['sort'];
            }
            if ($patch !== []) {
                $this->company->updateDept($companyId, $operator, $jdy, $patch);
                $flat[$jdy] = array_merge($existing, $patch);
                $changed = true;
            }
            if ($existing['parent_id'] !== null && (int) $existing['parent_id'] !== $parentJdy && $jdy !== $parentJdy) {
                $this->company->moveDept($companyId, $operator, $jdy, $parentJdy);
                $flat[$jdy]['parent_id'] = $parentJdy;
                $changed = true;
            }
            $report->bump($changed ? 'depts_updated' : 'depts_unchanged');
        }

        $this->upsertDeptMap($maps, $companyId, $yhId, $jdy, $n);

        return $jdy;
    }

    /** @param array<string, BridgeDeptMap> $maps */
    private function upsertDeptMap(array &$maps, int $companyId, string $yhId, int $jdyId, array $n): void
    {
        $map = $maps[$yhId] ?? null;
        $attrs = ['jdy_dept_id' => $jdyId, 'name' => mb_substr($n['name'], 0, 128), 'yh_parent_id' => $n['parentId'], 'status' => 'active'];
        if ($map === null) {
            $maps[$yhId] = BridgeDeptMap::query()->create(['company_id' => $companyId, 'yh_dept_id' => $yhId] + $attrs);
        } else {
            $map->fill($attrs)->save();
        }
    }

    /**
     * 平铺或嵌套的部门报文 → [yhId => {id, parentId, name, sort, active}]，顺序保留。
     *
     * @param  list<array<string, mixed>>  $depts
     * @return array<string, array{id: string, parentId: ?string, name: string, sort: int, active: bool}>
     */
    public function normalizeDepts(array $depts, ?string $parentOverride = null): array
    {
        $out = [];
        foreach ($depts as $d) {
            if (! is_array($d)) {
                continue;
            }
            $id = Payload::str($d, ['id', 'deptId', 'dept_id', 'yhDeptId', 'yh_dept_id']);
            if ($id === '') {
                continue;
            }
            $pid = $parentOverride ?? Payload::strOrNull($d, ['parentId', 'parent_id', 'pid', 'parentDeptId']);
            if ($pid === '0' || $pid === $id) {
                $pid = null;
            }
            $name = Payload::str($d, ['name', 'deptName', 'dept_name', 'title']);
            if ($name === '') {
                $name = '部门'.$id;
            }
            $out[$id] = [
                'id' => $id,
                'parentId' => $pid,
                'name' => mb_substr($name, 0, 128),
                'sort' => Payload::int($d, ['sort', 'sortOrder', 'sort_order', 'order']),
                'active' => self::isActive(Payload::get($d, ['status', 'state'])),
            ];
            $children = Payload::get($d, ['children', 'child', 'subs']);
            if (is_array($children) && $children !== []) {
                foreach ($this->normalizeDepts(array_values($children), $id) as $cid => $c) {
                    $out[$cid] = $c;
                }
            }
        }

        return $out;
    }

    // =============================================================== 成员

    /**
     * @param  list<array<string, mixed>>  $members
     * @param  bool  $prune  映射里有、本次没有的成员按离开处理（对账）
     */
    public function syncMembers(BridgeTenant $tenant, array $members, bool $prune, ?SyncReport $report = null, ?string $eventType = null): SyncReport
    {
        $report ??= new SyncReport;
        $companyId = (int) $tenant->company_id;
        $rows = $this->normalizeMembers($members, $eventType);
        if ($rows === [] && ! $prune) {
            return $report;
        }
        $operator = $this->tenants->operatorId($tenant);
        $root = $this->tenants->rootDeptId($tenant);
        $roleMap = is_array($tenant->role_map_json) ? $tenant->role_map_json : null;

        /** @var array<string, BridgeMemberMap> $maps */
        $maps = BridgeMemberMap::query()->where('company_id', $companyId)->get()->keyBy('yh_staff_id')->all();
        /** @var array<string, int> $deptMap */
        $deptMap = BridgeDeptMap::query()->where('company_id', $companyId)->where('status', 'active')
            ->pluck('jdy_dept_id', 'yh_dept_id')->map(static fn ($v): int => (int) $v)->all();

        // 契约 v1.2 §4.5：席位上限 = 最近一条 TENANT_PLAN.seats（null = 不限，由津点云自己的套餐档兜底）。
        // 在册人数取 company-service 成员总数；对账带 prune 时，本次要移出的人先从在册数里扣掉，避免换人时被误判满员。
        $seats = BridgeTenantPlan::forCompany($companyId)?->seats;
        $this->seats = $seats;
        $this->seatsUsed = null;
        if ($seats !== null) {
            $this->seatsUsed = (int) ($this->company->members($companyId, ['page' => 1, 'page_size' => 1])['total'] ?? 0);
            if ($prune) {
                $incoming = array_fill_keys(array_column($rows, 'staffId'), true);
                foreach ($maps as $staffId => $map) {
                    if ($map->status === 'active' && $map->jdy_iam_id > 0 && ! isset($incoming[(string) $staffId])) {
                        $this->seatsUsed = max(0, $this->seatsUsed - 1);
                    }
                }
            }
            $report->seats = $seats;
            $report->seatsUsed = $this->seatsUsed;
        }

        $seen = [];
        foreach ($rows as $m) {
            $staffId = $m['staffId'];
            $seen[$staffId] = true;
            $map = $maps[$staffId] ?? null;
            try {
                if (($m['userId'] === null || $m['userId'] === '') && $m['active']) {
                    // 待入职：还没有普惠智巡账号，跳过（不建号）。
                    // 契约 §4.2：档案已删除 / 归档的成员 data = {staffId, status: REMOVED, name, phone} 没有 userId，但要照常下线 → 不走这里
                    $this->touchMap($maps, $companyId, $staffId, $m, ['status' => 'skipped']);
                    $report->bump('members_skipped');

                    continue;
                }
                if (! $m['active'] && $m['phone'] === null) {
                    // 下线报文可能连手机号都没有：按映射里的 iam id / 手机号找人
                    $m['phone'] = $map?->phone;
                }
                if ($m['phone'] === null) {
                    if (! $m['active'] && ($map === null || ! ($map->jdy_iam_id > 0))) {
                        // 没映射也没手机号：津点云里本来就没有这个人，下线无事可做
                        $this->touchMap($maps, $companyId, $staffId, $m, ['status' => 'removed', 'last_synced_at' => now()]);
                        $report->bump('members_unchanged');

                        continue;
                    }
                    if ($m['active']) {
                        $report->failMember($staffId, null, '手机号缺失或不是 11 位大陆手机号', 'PHONE_INVALID');

                        continue;
                    }
                }
                if ($m['active']) {
                    $this->upsertMember($companyId, $operator, $root, $roleMap, $deptMap, $m, $map, $maps, $report);
                } else {
                    $this->leaveMember($companyId, $operator, $m, $map, $maps, $report);
                }
            } catch (BridgeException $e) {
                if ($e->status >= 500) {
                    throw $e;
                }
                $report->failMember($staffId, $m['phone'], $e->getMessage(), $e->errorCode);
            }
        }

        if ($prune) {
            foreach ($maps as $staffId => $map) {
                if (isset($seen[(string) $staffId]) || $map->status !== 'active') {
                    continue;
                }
                $m = [
                    'staffId' => (string) $staffId, 'userId' => $map->yh_user_id, 'name' => (string) $map->display_name,
                    'phone' => $map->phone, 'deptId' => null, 'employeeNo' => null, 'position' => null,
                    'status' => 'ENDED', 'level' => $map->yh_level, 'active' => false,
                ];
                try {
                    $this->leaveMember($companyId, $operator, $m, $map, $maps, $report);
                } catch (BridgeException $e) {
                    if ($e->status >= 500) {
                        throw $e;
                    }
                    $report->failMember((string) $staffId, $map->phone, '对账移出失败：'.$e->getMessage(), $e->errorCode);
                }
            }
        }

        if ($seats !== null) {
            $report->seatsUsed = $this->seatsUsed;
        }
        $tenant->last_event_at = now();
        $tenant->save();

        return $report;
    }

    /**
     * @param  array<string, string>|null  $roleMap
     * @param  array<string, int>  $deptMap
     * @param  array<string, BridgeMemberMap>  $maps
     */
    private function upsertMember(int $companyId, int $operator, int $root, ?array $roleMap, array $deptMap, array $m, ?BridgeMemberMap $map, array &$maps, SyncReport $report): void
    {
        $identity = $this->roles->map($m['level'], $roleMap);
        $deptJdy = ($m['deptId'] !== null && isset($deptMap[$m['deptId']])) ? $deptMap[$m['deptId']] : $root;
        $displayName = mb_substr($m['name'] !== '' ? $m['name'] : Phone::mask($m['phone']), 0, 64);
        $employeeNo = $m['employeeNo'] !== null ? mb_substr($m['employeeNo'], 0, 32) : null;

        $existing = $this->findExisting($companyId, $map, $m['phone']);

        $hold = $this->claimHold($companyId, $m, $map, $existing, $maps);
        if ($hold !== null) {
            // 不算失败（不让对端因为 4xx 反复重投 / 标 DEAD），只在回执里说明这个人要人工确认
            if ($hold['pend']) {
                $this->touchMap($maps, $companyId, $m['staffId'], $m, ['status' => 'pending', 'last_synced_at' => now()]);
            }
            $report->warn('成员 '.Phone::mask($m['phone'])."（staffId={$m['staffId']}）未自动关联：{$hold['reason']}。需津点云管理员确认后生效（{$hold['code']}）");
            $report->bump('members_pending');
            Log::warning('bridge.member_claim_held', ['company_id' => $companyId, 'staff_id' => $m['staffId'], 'phone' => Phone::mask($m['phone']), 'code' => $hold['code']]);

            return;
        }

        if ($existing === null) {
            if ($this->seats !== null && $this->seatsUsed !== null && $this->seatsUsed >= $this->seats) {
                // 契约 §4.5：超出席位返回 409，message 里带 seats（方案 §5.5 D：「成员配额已满（30/30）」）
                $report->failMember($m['staffId'], $m['phone'], "成员配额已满（{$this->seatsUsed}/{$this->seats}）", 'SEATS_EXCEEDED');
                $this->touchMap($maps, $companyId, $m['staffId'], $m, ['status' => 'skipped']);

                return;
            }
            $data = [
                'mobile' => $m['phone'],
                'display_name' => $displayName,
                'permission_level' => $identity,
                'dept_id' => $deptJdy,
            ];
            if ($employeeNo !== null && $employeeNo !== '') {
                $data['employee_no'] = $employeeNo;
            }
            try {
                $created = $this->company->createMember($companyId, $operator, $data);
                $this->touchMap($maps, $companyId, $m['staffId'], $m, [
                    'jdy_user_id' => (int) ($created['user_id'] ?? 0) ?: null,
                    'jdy_iam_id' => (int) ($created['id'] ?? 0) ?: null,
                    'identity' => $identity,
                    'status' => 'active',
                    'last_synced_at' => now(),
                ]);
                $report->bump('members_created');
                if ($this->seatsUsed !== null) {
                    $this->seatsUsed++;
                }
                if (! empty($created['user_id'])) {
                    $report->externalIds[$m['staffId']] = (int) $created['user_id'];
                }

                return;
            } catch (BridgeException $e) {
                // 已是成员（并发 / 列表接口没搜到）→ 走更新
                if ($e->status === 409 && str_contains($e->getMessage(), '已是本企业成员')) {
                    $existing = $this->company->findMemberByMobile($companyId, $m['phone']);
                }
                if ($existing === null) {
                    throw $e;
                }
            }
        }

        $iamId = (int) $existing['id'];
        $userId = (int) ($existing['user_id'] ?? 0);
        $patch = [];
        if ((string) ($existing['display_name'] ?? '') !== $displayName && $m['name'] !== '') {
            $patch['display_name'] = $displayName;
        }
        if ($employeeNo !== null && $employeeNo !== '' && (string) ($existing['employee_no'] ?? '') !== $employeeNo) {
            $patch['employee_no'] = $employeeNo;
        }
        $curDepts = array_map(static fn (array $d): int => (int) $d['dept_id'], (array) ($existing['departments'] ?? []));
        if ((int) ($existing['primary_dept_id'] ?? 0) !== $deptJdy || $curDepts !== [$deptJdy]) {
            $patch['departments'] = [['dept_id' => $deptJdy, 'is_dept_head' => false]];
            $patch['primary_dept_id'] = $deptJdy;
        }
        $pinned = $map !== null && $map->pin_identity;
        $isCreator = (bool) ($existing['is_creator'] ?? false) || $userId === $this->company->creatorUserId($companyId);
        if (! $pinned && ! $isCreator && (string) ($existing['permission_level'] ?? '') !== $identity) {
            $patch['permission_level'] = $identity;
        } elseif ($isCreator && (string) ($existing['permission_level'] ?? '') !== $identity) {
            $report->warn("成员 ".Phone::mask($m['phone'])." 是企业创建者，身份保持 {$existing['permission_level']}，未按 roleMap 改为 {$identity}");
        }
        if (($existing['member_status'] ?? 'active') === 'frozen') {
            $patch['member_status'] = 'active';
        }
        if ($patch !== []) {
            $updated = $this->company->updateMember($companyId, $operator, $iamId, $patch);
            $userId = (int) ($updated['user_id'] ?? $userId);
            $report->bump('members_updated');
        } else {
            $report->bump('members_unchanged');
        }
        $this->touchMap($maps, $companyId, $m['staffId'], $m, [
            'jdy_user_id' => $userId ?: null,
            'jdy_iam_id' => $iamId,
            'identity' => $pinned || $isCreator ? (string) ($existing['permission_level'] ?? $identity) : $identity,
            'status' => 'active',
            'last_synced_at' => now(),
        ]);
        if ($userId > 0) {
            $report->externalIds[$m['staffId']] = $userId;
        }
    }

    /**
     * 复核 R2-04：对端事件里的手机号只是对端的说法。事件按手机号「认领」到的人，哪些可以自动关联、哪些必须等人工确认。
     *
     * 原来只要手机号对得上就把映射指过去（并按事件里的等级改这个人的权限），于是「SSO 要求有成员映射」这道闸
     * 可以由同一个对端先推一条 MEMBER 事件来满足：把映射指到企业原有的管理员、把超管降级、把别人已有的平台账号拉进企业。
     *
     * 规则：
     *  1) 已标「待确认」的映射，事件永远不能自己把它变成有效，只能人工确认（POST /admin/members/map）；
     *  2) 已经指向某个平台账号的映射，事件不能把它改指到另一个账号（含「原成员不在了、按新手机号新建一个账号」）；
     *  3) 新映射按手机号命中企业现有成员时，只有普通成员（employee，且不是创建者）可以自动关联；
     *     管理员、超管、创建者、看不出等级的，以及已经被别的 staff 关联的人，都要人工确认——并且不改这个人的任何资料和权限；
     *  4) 新映射的手机号在平台上已有账号、但不是本企业成员：不自动拉进企业（令牌是账号级的），要人工确认；
     *  5) 手机号在平台上没有账号：照常新建（全新账号，没有别处的权限）。
     *
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, BridgeMemberMap>  $maps
     * @return array{code: string, reason: string, pend: bool}|null  null = 可以继续
     */
    private function claimHold(int $companyId, array $m, ?BridgeMemberMap $map, ?array $existing, array $maps): ?array
    {
        if ($map !== null && $map->status === 'pending') {
            return ['code' => 'MAP_CONFIRM_REQUIRED', 'reason' => '该成员的关联正在等待确认', 'pend' => false];
        }
        $boundUser = $map !== null && $map->jdy_user_id > 0 ? (int) $map->jdy_user_id : 0;
        $existingUser = $existing !== null ? (int) ($existing['user_id'] ?? 0) : 0;

        if ($boundUser > 0) {
            if ($existing !== null) {
                // 仍是映射里的那个人 → 正常同步；按手机号找到的是另一个人 → 拒绝改指（映射保持原样）
                return $existingUser === $boundUser ? null
                    : ['code' => 'MAP_REPOINT_REFUSED', 'reason' => '该成员已关联津点云里的另一个账号，手机号变更不会自动改关联', 'pend' => false];
            }
            // 原成员已不在企业里：只有手机号对应的平台账号还是映射里那个账号才允许重新加入
            $account = $this->platformAccountId($m['phone'], $companyId);

            return $account === $boundUser ? null
                : ['code' => 'MAP_REPOINT_REFUSED', 'reason' => '该成员已关联津点云里的另一个账号，手机号变更不会自动改关联', 'pend' => false];
        }

        if ($existing !== null) {
            $level = (string) ($existing['permission_level'] ?? '');
            $creator = ! array_key_exists('is_creator', $existing) || ! empty($existing['is_creator'])
                || $existingUser <= 0 || $existingUser === $this->company->creatorUserId($companyId);
            if ($level !== 'employee' || $creator) {
                return ['code' => 'MAP_CONFIRM_REQUIRED', 'reason' => '手机号对应的是企业里已有的管理员 / 创建者（或无法确认其身份）', 'pend' => true];
            }
            foreach ($maps as $staffId => $other) {
                if ((string) $staffId !== $m['staffId'] && (int) $other->jdy_user_id === $existingUser) {
                    return ['code' => 'MAP_CONFIRM_REQUIRED', 'reason' => '手机号对应的成员已经关联了另一份成员档案', 'pend' => true];
                }
            }

            return null;
        }

        if ($this->platformAccountId($m['phone'], $companyId) !== null) {
            return ['code' => 'MAP_CONFIRM_REQUIRED', 'reason' => '手机号在津点云已有账号但不是本企业成员，不会自动加入企业', 'pend' => true];
        }

        return null;
    }

    /** 手机号对应的平台账号 id；没有账号返回 null。查不了（没注入 users 客户端）按「有账号」处理，返回 0 */
    private function platformAccountId(?string $phone, int $companyId): ?int
    {
        if ($phone === null) {
            return null;
        }
        if ($this->users === null) {
            return 0;
        }
        $u = $this->users->lookupByMobile($phone, $companyId);

        return $u === null ? null : (int) ($u['id'] ?? 0);
    }

    /** @param array<string, BridgeMemberMap> $maps */
    private function leaveMember(int $companyId, int $operator, array $m, ?BridgeMemberMap $map, array &$maps, SyncReport $report): void
    {
        // 复核 R2-04：下线只对「桥的映射里确实指向的那个成员」生效。原来没有映射时会按事件里的手机号去找人，
        // 对端一条 REMOVED 事件就能把企业里任何（非创建者的）成员移出去。待确认的映射同样不作数。
        $existing = null;
        if ($map !== null && $map->status !== 'pending') {
            if ($map->jdy_iam_id > 0) {
                $existing = $this->company->member($companyId, (int) $map->jdy_iam_id);
            } elseif ($map->jdy_user_id > 0 && $map->phone !== null) {
                // 映射里只有平台 user_id（SSO 建的、或人工确认的）：按映射自己记的手机号找，不用事件里的手机号
                $existing = $this->company->findMemberByMobile($companyId, (string) $map->phone);
            }
            if ($existing !== null && $map->jdy_user_id > 0 && (int) ($existing['user_id'] ?? 0) !== (int) $map->jdy_user_id) {
                $existing = null;
            }
        }
        if ($existing === null && $map !== null && $map->status === 'pending') {
            $report->bump('members_unchanged');

            return;
        }
        if ($existing === null) {
            $this->touchMap($maps, $companyId, $m['staffId'], $m, ['status' => 'removed', 'last_synced_at' => now()]);
            $report->bump('members_unchanged');

            return;
        }
        if (! empty($existing['is_creator']) || (int) ($existing['user_id'] ?? 0) === $this->company->creatorUserId($companyId)) {
            $report->warn('成员 '.Phone::mask($m['phone']).' 是企业创建者，桥不移出 / 冻结，请在津点云里人工处理');
            $this->touchMap($maps, $companyId, $m['staffId'], $m, ['status' => 'skipped', 'last_synced_at' => now()]);
            $report->bump('members_skipped');

            return;
        }
        $iamId = (int) $existing['id'];
        $userId = (int) ($existing['user_id'] ?? 0);
        if ($this->leaveAction === 'freeze') {
            if (($existing['member_status'] ?? '') !== 'frozen') {
                $this->company->updateMember($companyId, $operator, $iamId, ['member_status' => 'frozen']);
            }
            $this->touchMap($maps, $companyId, $m['staffId'], $m, ['jdy_user_id' => $userId ?: null, 'jdy_iam_id' => $iamId, 'status' => 'frozen', 'last_synced_at' => now()]);
            $report->bump('members_frozen');
        } else {
            $this->company->removeMember($companyId, $operator, $iamId);
            $this->touchMap($maps, $companyId, $m['staffId'], $m, ['jdy_user_id' => $userId ?: null, 'jdy_iam_id' => null, 'status' => 'removed', 'last_synced_at' => now()]);
            $report->bump('members_removed');
        }
        if ($userId > 0) {
            $report->externalIds[$m['staffId']] = $userId;
        }
    }

    /** 先按映射里的 iam id 查，再按手机号查 */
    private function findExisting(int $companyId, ?BridgeMemberMap $map, ?string $phone): ?array
    {
        if ($map !== null && $map->jdy_iam_id > 0) {
            $byId = $this->company->member($companyId, (int) $map->jdy_iam_id);
            if ($byId !== null && ($phone === null || (string) ($byId['mobile'] ?? '') === $phone || empty($byId['mobile']))) {
                return $byId;
            }
        }
        if ($phone === null) {
            return null;
        }

        return $this->company->findMemberByMobile($companyId, $phone);
    }

    /** @param array<string, BridgeMemberMap> $maps */
    private function touchMap(array &$maps, int $companyId, string $staffId, array $m, array $attrs): void
    {
        $base = [
            'yh_user_id' => $m['userId'] !== null && $m['userId'] !== '' ? (string) $m['userId'] : null,
            'phone' => $m['phone'],
            'yh_level' => $m['level'] !== null ? mb_substr((string) $m['level'], 0, 16) : null,
            'display_name' => $m['name'] !== '' ? mb_substr($m['name'], 0, 64) : null,
        ];
        $map = $maps[$staffId] ?? null;
        if ($map === null) {
            $maps[$staffId] = BridgeMemberMap::query()->create(['company_id' => $companyId, 'yh_staff_id' => $staffId] + $attrs + $base);
        } else {
            $map->fill($attrs + array_filter($base, static fn ($v) => $v !== null))->save();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $members
     * @return list<array{staffId: string, userId: ?string, name: string, phone: ?string, deptId: ?string, employeeNo: ?string, position: ?string, status: string, level: ?string, active: bool}>
     */
    public function normalizeMembers(array $members, ?string $eventType = null): array
    {
        $out = [];
        $typeSaysLeft = $eventType !== null && preg_match('/remov|delet|end|suspend|disabl|leav|offboard|quit|resign|frozen|freeze/i', $eventType) === 1;
        foreach ($members as $m) {
            if (! is_array($m)) {
                continue;
            }
            // 兼容 {staff: {...}, user: {...}} 包法
            if (isset($m['staff']) && is_array($m['staff'])) {
                $m = array_merge($m['staff'], array_diff_key($m, ['staff' => 1]));
            }
            $user = isset($m['user']) && is_array($m['user']) ? $m['user'] : [];
            $staffId = Payload::str($m, ['staffId', 'staff_id', 'id']);
            if ($staffId === '') {
                continue;
            }
            $status = strtoupper(Payload::str($m, ['status', 'state', 'memberStatus', 'member_status']));
            $active = $status === '' ? ! $typeSaysLeft : self::isActive($status);
            $deptId = Payload::strOrNull($m, ['deptId', 'dept_id', 'departmentId', 'primaryDeptId', 'primary_dept_id']);
            if ($deptId === null) {
                $deptIds = Payload::get($m, ['deptIds', 'dept_ids', 'departments']);
                if (is_array($deptIds) && $deptIds !== []) {
                    $first = reset($deptIds);
                    $deptId = is_array($first) ? Payload::strOrNull($first, ['deptId', 'dept_id', 'id']) : (is_scalar($first) ? (string) $first : null);
                }
            }
            $out[] = [
                'staffId' => mb_substr($staffId, 0, 64),
                'userId' => Payload::strOrNull($m, ['userId', 'user_id', 'yhUserId']) ?? Payload::strOrNull($user, ['id', 'userId']),
                'name' => Payload::str($m, ['name', 'displayName', 'display_name', 'realName', 'nickname']) ?: Payload::str($user, ['name', 'nickname']),
                'phone' => Phone::normalize(Payload::get($m, ['phone', 'mobile']) ?? Payload::get($user, ['phone', 'mobile'])),
                'deptId' => $deptId === '0' ? null : $deptId,
                'employeeNo' => Payload::strOrNull($m, ['employeeNo', 'employee_no', 'jobNumber', 'staffNo']),
                'position' => Payload::strOrNull($m, ['position', 'title', 'post']),
                'status' => $status !== '' ? $status : ($active ? 'ACTIVE' : 'ENDED'),
                'level' => Payload::strOrNull($m, ['level', 'role', 'identity', 'bridgeLevel']),
                'active' => $active,
            ];
        }

        return $out;
    }

    public static function isActive(mixed $status): bool
    {
        if ($status === null || $status === '') {
            return true;
        }
        if (is_bool($status)) {
            return $status;
        }
        $s = strtoupper(trim((string) $status));

        return in_array($s, ['ACTIVE', 'ENABLED', 'ENABLE', 'NORMAL', 'ON', '1', 'TRUE', 'IN_SERVICE', 'EMPLOYED'], true);
    }
}
