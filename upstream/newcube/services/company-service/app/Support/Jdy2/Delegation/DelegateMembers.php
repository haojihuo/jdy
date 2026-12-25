<?php

namespace App\Support\Jdy2\Delegation;

use App\Domain\Org\OrgDeptService;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgUserDept;
use App\Models\Tenant\SysAppAccessMember;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托影子成员。
 *
 * 为什么要有影子成员：下游只认 X-User-Id 再去目标租户库 iam_user 里找人（P5 §1.1），没有 iam_user 的人什么都做不了。
 * 做法：
 *  - 在目标租户库建一条 iam_user，remark 打 REMARK 标记，显示名「张三（某服务商）」，挂到自动建的部门「外部服务人员」；
 *  - 生产（只做数据维护）：级别 employee，并给范围内系统加 sys_app_access_member；
 *    沙箱：lead / builder 给 super_admin（沙箱里只有这张委托单自己的东西，整个企业随委托销毁），其余角色 employee；
 *  - 不走上游 OrgMemberService，所以不经过名额校验；名额计数处另有 ShadowSeatScope 把影子行排除（不占配额）；
 *  - 主库 jdy2_delegate_members 记一行，委托结束软删 iam_user、撤掉本行加过的访问成员。
 * 同一人同时有两张委托单进同一家企业时共用一条 iam_user，最后一张结束才软删。
 *
 * W3（F §5 第 17 条）：
 *  - replace 全有或全无：先把所有人的冲突查完（任何一人是客户正式成员就整组拒绝，一行不写），
 *    再在「主库 + 租户库」两个事务里一起写，中途任何异常两边一起回滚，不再出现「前几个人已进、后面的没进」。
 *  - 撤访问成员按「本行范围里的系统」撤，扣掉同一人其它有效委托单还要用的系统：
 *    上游 PUT access-members 是整表删了重插，access_ids 记的行 id 会失效，只按 id 撤会漏；
 *    两张委托单共用同一系统时，也不能因为先结束的那张把另一张的访问一起撤掉。
 */
final class DelegateMembers
{
    public const TABLE = 'jdy2_delegate_members';

    public const REMARK = 'jdy2-delegate:shadow';

    public const DEPT_NAME = '外部服务人员';

    /** 当前有效的登记行（带 X-Delegate-Id 的请求用它判断身份与范围）；拿不到返回 null（调用方按拒绝处理） */
    public static function active(int $companyId, int $userId, int $delegationId): ?object
    {
        if ($companyId <= 0 || $userId <= 0 || $delegationId <= 0) {
            return null;
        }
        $row = DB::table(self::TABLE)
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('delegation_id', $delegationId)
            ->whereNull('removed_at')
            ->first();
        if ($row === null) {
            return null;
        }
        if ($row->expires_at !== null && Carbon::parse($row->expires_at)->lte(Carbon::now())) {
            return null;
        }

        return $row;
    }

    public static function scopeOf(object $row): DelegateScope
    {
        return DelegateScope::fromJson($row->scope_json, (string) $row->target_kind);
    }

    /**
     * 目标企业是否沙箱企业：读 G 包的 jdy2_sandbox_companies（主库）。表不存在 = G 未部署 = 一律不是沙箱。
     */
    public static function isSandboxCompany(int $companyId): bool
    {
        if (! Schema::hasTable('jdy2_sandbox_companies')) {
            return false;
        }
        $q = DB::table('jdy2_sandbox_companies')->where('company_id', $companyId);
        if (Schema::hasColumn('jdy2_sandbox_companies', 'destroyed_at')) {
            $q->whereNull('destroyed_at');
        }

        return $q->exists();
    }

    /**
     * 整组替换 (company, delegation) 的影子成员。
     *
     * @param  array<string, mixed>  $data  见接口约定 §3
     * @return array{members: list<array{user_id:int, iam_user_id:int}>, removed: list<int>}
     *
     * @throws DelegateMemberConflict
     */
    public static function replace(array $data): array
    {
        $companyId = (int) $data['company_id'];
        $delegationId = (int) $data['delegation_id'];
        $kind = (string) $data['target_kind'];
        $now = Carbon::now();

        // 目标类型与企业性质必须一致：沙箱授权给 super_admin，绝不能落到真实企业上
        $isSandbox = self::isSandboxCompany($companyId);
        if ($kind === 'sandbox' && ! $isSandbox) {
            throw new DelegateMemberConflict('NOT_A_SANDBOX_COMPANY', '目标企业不是沙箱企业');
        }
        if ($kind === 'production' && $isSandbox) {
            throw new DelegateMemberConflict('TARGET_KIND_MISMATCH', '沙箱企业不能按生产授权');
        }

        app(TenantMysqlMigrationService::class)->ensureSchema($companyId);
        $scope = new DelegateScope($data['scope'] ?? [], $kind);
        $wanted = [];
        foreach ((array) ($data['members'] ?? []) as $m) {
            $uid = (int) ($m['user_id'] ?? 0);
            if ($uid > 0) {
                $wanted[$uid] = $m;
            }
        }

        // 写之前先查完冲突：有一个人不能进，整组都不动（全有或全无）
        self::assertNoMemberConflicts($companyId, array_keys($wanted));

        return self::inTransactions(fn (): array => self::applyReplace($data, $companyId, $delegationId, $kind, $scope, $wanted, $now));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $wanted
     * @return array{members: list<array{user_id:int, iam_user_id:int}>, removed: list<int>}
     */
    private static function applyReplace(array $data, int $companyId, int $delegationId, string $kind, DelegateScope $scope, array $wanted, Carbon $now): array
    {
        $existing = DB::table(self::TABLE)->where('company_id', $companyId)->where('delegation_id', $delegationId)
            ->whereNull('removed_at')->get()->keyBy(static fn ($r) => (int) $r->user_id);

        $out = [];
        foreach ($wanted as $uid => $m) {
            $level = self::levelFor($kind, (string) ($m['role'] ?? ''));
            $name = self::displayName((string) ($m['display_name'] ?? ''), (string) ($data['partner_name'] ?? ''));
            $old = $existing->get($uid);
            $meta = $old !== null && $old->meta_json ? (json_decode((string) $old->meta_json, true) ?: []) : [];

            [$iamId, $restore] = self::ensureShadow($companyId, $uid, $name, $level);
            if ($restore !== null && ! isset($meta['restore'])) {
                $meta['restore'] = $restore;
            }
            $meta['access_ids'] = self::syncAccess($companyId, $iamId, $kind === 'production' ? $scope->systemIds() : [], (array) ($meta['access_ids'] ?? []));

            $row = [
                'iam_user_id' => $iamId,
                'delegation_no' => (string) ($data['delegation_no'] ?? ''),
                'partner_subject_id' => (int) ($data['partner_subject_id'] ?? 0),
                'partner_name' => mb_substr((string) ($data['partner_name'] ?? ''), 0, 128),
                'target_kind' => $kind,
                'role' => (string) ($m['role'] ?? ''),
                'scope_json' => json_encode($data['scope'] ?? ['systems' => []], JSON_UNESCAPED_UNICODE),
                'meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                'expires_at' => isset($data['expires_at']) ? Carbon::parse((string) $data['expires_at']) : null,
                'removed_at' => null,
                'updated_at' => $now,
            ];
            $any = DB::table(self::TABLE)->where('company_id', $companyId)->where('user_id', $uid)->where('delegation_id', $delegationId)->first();
            if ($any === null) {
                DB::table(self::TABLE)->insert($row + ['company_id' => $companyId, 'user_id' => $uid, 'delegation_id' => $delegationId, 'created_at' => $now]);
            } else {
                DB::table(self::TABLE)->where('id', $any->id)->update($row);
            }
            $out[] = ['user_id' => $uid, 'iam_user_id' => $iamId];
        }

        $removed = [];
        foreach ($existing as $uid => $old) {
            if (! isset($wanted[$uid])) {
                self::removeRow($old);
                $removed[] = (int) $uid;
            }
        }

        return ['members' => $out, 'removed' => $removed];
    }

    /**
     * 任何一个要进来的人已经是客户企业的正式在职成员 → 整组拒绝（409，列出是哪些人），什么都不写。
     *
     * @param  list<int>  $userIds
     *
     * @throws DelegateMemberConflict
     */
    private static function assertNoMemberConflicts(int $companyId, array $userIds): void
    {
        if ($userIds === []) {
            return;
        }
        $bad = [];
        foreach (IamUser::withTrashed()->where('company_id', $companyId)->whereIn('user_id', $userIds)->get() as $iam) {
            if (! $iam->trashed() && ! self::isShadow($iam)) {
                $bad[] = (int) $iam->user_id;
            }
        }
        if ($bad !== []) {
            sort($bad);
            throw new DelegateMemberConflict('MEMBER_ALREADY_IN_COMPANY', '以下员工已是客户企业的成员，不能作为委托人员进入；本次指派未生效', ['user_ids' => $bad]);
        }
    }

    /**
     * 主库（登记表）与租户库（iam_user / 部门 / 访问成员）各开一个事务，一起提交、一起回滚。
     * 两个库不是同一个 XA 事务：只有「主库已提交、租户库提交失败」这一瞬间会不一致，那时 partner 的 AccessSync 记错误、每分钟整组重推，
     * replace 本身幂等，下一次会补齐。测试环境两个连接可能是同一个库，同名就只开一个。
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private static function inTransactions(callable $fn): mixed
    {
        $main = DB::connection()->getName();
        $tenant = IamUser::query()->getModel()->getConnectionName() ?? $main;
        if ($tenant === $main) {
            return DB::connection($main)->transaction($fn);
        }

        return DB::connection($main)->transaction(fn () => DB::connection($tenant)->transaction($fn));
    }

    /** @return list<int> 被移除的 user_id */
    public static function remove(int $companyId, int $delegationId, ?int $userId = null): array
    {
        $q = DB::table(self::TABLE)->where('company_id', $companyId)->where('delegation_id', $delegationId)->whereNull('removed_at');
        if ($userId !== null && $userId > 0) {
            $q->where('user_id', $userId);
        }
        $rows = $q->get();
        if ($rows->isEmpty()) {
            return [];
        }
        // 沙箱已经拆了（或正在拆）：人跟着库一起没了，只把登记收掉，不去碰租户库
        if (SandboxCompanies::isGone($companyId) === true) {
            $now = Carbon::now();
            DB::table(self::TABLE)->whereIn('id', $rows->pluck('id')->all())->update(['removed_at' => $now, 'updated_at' => $now]);

            return $rows->map(static fn (object $r): int => (int) $r->user_id)->values()->all();
        }
        app(TenantMysqlMigrationService::class)->ensureSchema($companyId);
        $out = [];
        foreach ($rows as $row) {
            self::removeRow($row);
            $out[] = (int) $row->user_id;
        }

        return $out;
    }

    private static function removeRow(object $row): void
    {
        $now = Carbon::now();
        $companyId = (int) $row->company_id;
        $iamId = (int) $row->iam_user_id;
        $meta = $row->meta_json ? (json_decode((string) $row->meta_json, true) ?: []) : [];

        DB::table(self::TABLE)->where('id', $row->id)->update(['removed_at' => $now, 'updated_at' => $now]);

        // 同一人在这家企业的其它有效委托单（共用这条影子 iam_user）还要用的系统：这些系统的访问不能撤
        $otherRows = DB::table(self::TABLE)->where('company_id', $companyId)->where('user_id', (int) $row->user_id)
            ->whereNull('removed_at')->get();
        $stillNeeded = [];
        foreach ($otherRows as $o) {
            if ((string) $o->target_kind === 'production') {
                foreach (self::scopeOf($o)->systemIds() as $sid) {
                    $stillNeeded[(int) $sid] = true;
                }
            }
        }

        // 本行加过的访问成员撤掉：按记下的行 id，再按本行范围里的系统兜一遍（上游整表重写后行 id 会变）。
        // 客户自己给这个人加的其它系统的访问不在本行范围里，不动。
        $accessIds = array_values(array_filter(array_map('intval', (array) ($meta['access_ids'] ?? []))));
        $mySystems = (string) $row->target_kind === 'production' ? self::scopeOf($row)->systemIds() : [];
        $dropSystems = array_values(array_filter(array_map('intval', $mySystems), static fn (int $sid) => ! isset($stillNeeded[$sid])));
        if ($iamId > 0 && ($accessIds !== [] || $dropSystems !== [])) {
            SysAppAccessMember::query()->where('company_id', $companyId)->where('iam_user_id', $iamId)
                ->where(function ($q) use ($accessIds, $dropSystems): void {
                    $q->whereIn('id', $accessIds === [] ? [0] : $accessIds)->orWhereIn('system_app_id', $dropSystems === [] ? [0] : $dropSystems);
                })
                ->when($stillNeeded !== [], fn ($q) => $q->whereNotIn('system_app_id', array_keys($stillNeeded)))
                ->delete();
        }

        // 同一人还有别的有效委托在这家企业：影子 iam_user 保留
        $others = $otherRows->isNotEmpty();
        if ($others || $iamId <= 0) {
            return;
        }

        DB::connection(IamUser::query()->getModel()->getConnectionName())->transaction(function () use ($companyId, $iamId, $meta): void {
            /** @var IamUser|null $iam */
            $iam = IamUser::withTrashed()->where('company_id', $companyId)->where('id', $iamId)->first();
            if ($iam === null || ! self::isShadow($iam)) {
                return; // 已经被客户改成正式成员（remark 被改掉）了：不动
            }
            OrgUserDept::query()->where('company_id', $companyId)->where('iam_user_id', $iamId)->delete();
            if (isset($meta['restore']) && is_array($meta['restore'])) {
                // 复用过的历史成员行：字段还原，保持软删
                $iam->forceFill($meta['restore']);
            }
            $iam->save();
            if (! $iam->trashed()) {
                $iam->delete();
            }
        });
    }

    public static function isShadow(IamUser $iam): bool
    {
        return str_starts_with((string) ($iam->remark ?? ''), 'jdy2-delegate:');
    }

    /**
     * @return array{0: int, 1: array<string, mixed>|null} [iam_user_id, 复用历史行时它原来的字段]
     *
     * @throws DelegateMemberConflict
     */
    private static function ensureShadow(int $companyId, int $userId, string $displayName, string $level): array
    {
        return DB::connection(IamUser::query()->getModel()->getConnectionName())->transaction(function () use ($companyId, $userId, $displayName, $level): array {
            /** @var IamUser|null $iam */
            $iam = IamUser::withTrashed()->where('company_id', $companyId)->where('user_id', $userId)->lockForUpdate()->first();
            $restore = null;

            if ($iam !== null && ! $iam->trashed() && ! self::isShadow($iam)) {
                // 已经是这家企业的正式成员：不能再以外部人员身份进来（会把两种身份搅在一条 iam_user 上）
                throw new DelegateMemberConflict('MEMBER_ALREADY_IN_COMPANY', '该员工已是客户企业的成员，不能作为委托人员进入');
            }

            $deptId = self::externalDeptId($companyId);
            if ($iam !== null && $iam->trashed() && ! self::isShadow($iam)) {
                // 以前是这家企业的成员、已离开：复用这一行（iam_user 按 user_id 唯一），移除时把原字段还回去
                $restore = [
                    'display_name' => $iam->display_name,
                    'permission_level' => $iam->permission_level,
                    'primary_dept_id' => $iam->primary_dept_id,
                    'employee_no' => $iam->employee_no,
                    'email' => $iam->email,
                    'remark' => $iam->remark,
                    'employment_status' => $iam->employment_status,
                ];
            }

            if ($iam === null) {
                $iam = IamUser::query()->create([
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'display_name' => $displayName,
                    'permission_level' => $level,
                    'primary_dept_id' => $deptId > 0 ? $deptId : null,
                    'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
                    'remark' => self::REMARK,
                    'created_by' => 0,
                ]);
            } else {
                if ($iam->trashed()) {
                    $iam->restore();
                }
                // 同一人两张委托单：级别取高的（沙箱 super_admin > employee）
                if (self::isShadow($iam) && $iam->permission_level === IamUser::PERMISSION_SUPER_ADMIN) {
                    $level = IamUser::PERMISSION_SUPER_ADMIN;
                }
                $iam->forceFill([
                    'display_name' => $displayName,
                    'permission_level' => $level,
                    'primary_dept_id' => $deptId > 0 ? $deptId : null,
                    'employee_no' => null,
                    'email' => null,
                    'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
                    'remark' => self::REMARK,
                ])->save();
            }

            if ($deptId > 0 && ! OrgUserDept::query()->where('company_id', $companyId)->where('iam_user_id', $iam->id)->where('dept_id', $deptId)->exists()) {
                OrgUserDept::query()->where('company_id', $companyId)->where('iam_user_id', $iam->id)->delete();
                OrgUserDept::query()->create([
                    'company_id' => $companyId,
                    'iam_user_id' => (int) $iam->id,
                    'dept_id' => $deptId,
                    'is_primary' => true,
                    'is_dept_head' => false,
                    'joined_at' => Carbon::now(),
                ]);
            }

            return [(int) $iam->id, $restore];
        });
    }

    /**
     * @param  list<int>  $systemIds  要有访问权的系统
     * @param  list<int>  $previousIds  本行以前加过的访问成员行 id
     * @return list<int> 本行现在负责的访问成员行 id
     */
    private static function syncAccess(int $companyId, int $iamId, array $systemIds, array $previousIds): array
    {
        $previousIds = array_values(array_filter(array_map('intval', $previousIds)));
        $mine = $previousIds === [] ? collect() : SysAppAccessMember::query()->whereIn('id', $previousIds)->get()->keyBy(static fn ($r) => (int) $r->system_app_id);
        $keep = [];
        foreach ($systemIds as $sid) {
            if ($mine->has($sid)) {
                $keep[] = (int) $mine->get($sid)->id;

                continue;
            }
            $exists = SysAppAccessMember::query()->where('company_id', $companyId)->where('system_app_id', $sid)->where('iam_user_id', $iamId)->first();
            if ($exists !== null) {
                continue; // 别人（或另一张委托单）加的，不归本行管
            }
            $keep[] = (int) SysAppAccessMember::query()->create([
                'company_id' => $companyId, 'system_app_id' => $sid, 'iam_user_id' => $iamId, 'status' => 1, 'granted_by' => 0,
            ])->id;
        }
        $drop = array_diff($previousIds, $keep);
        if ($drop !== []) {
            SysAppAccessMember::query()->whereIn('id', array_values($drop))->delete();
        }

        return array_values($keep);
    }

    private static function externalDeptId(int $companyId): int
    {
        $root = OrgDept::query()->where('company_id', $companyId)->whereNull('parent_id')->orderBy('id')->first();
        $q = OrgDept::query()->where('company_id', $companyId)->where('name', self::DEPT_NAME);
        $q = $root !== null ? $q->where('parent_id', $root->id) : $q->whereNull('parent_id');
        $dept = $q->first();
        if ($dept !== null) {
            return (int) $dept->id;
        }
        try {
            return (int) app(OrgDeptService::class)->create($companyId, $root?->id, self::DEPT_NAME, 9999)->id;
        } catch (\Throwable $e) {
            // 建部门失败不挡进入：影子成员不挂部门也能用，只是组织页里不归类
            Log::warning('jdy2.delegation.external_dept_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    private static function levelFor(string $kind, string $role): string
    {
        if ($kind === 'sandbox' && in_array($role, ['lead', 'builder'], true)) {
            return IamUser::PERMISSION_SUPER_ADMIN;
        }

        return IamUser::PERMISSION_EMPLOYEE;
    }

    private static function displayName(string $name, string $partner): string
    {
        $name = trim($name) !== '' ? trim($name) : '委托人员';
        $out = $partner !== '' ? $name.'（'.$partner.'）' : $name;

        return mb_substr($out, 0, 60);
    }
}

