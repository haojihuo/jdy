<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Http\Actor;
use App\Rbac\Directory;
use App\Rbac\PlatformMembers;
use App\Rbac\RoleChangeService;
use App\Rbac\SodChecker;
use App\Rbac\StaffMap;
use App\Support\Api;
use App\Support\OpsException;
use App\TwoFactor\TwoFactorService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 员工：列表 / 新增（关联平台企业用户）/ 详情 / 修改 / 停用 / 启用 / 离职 / 数据范围 / 重置 2FA / 提交授角色（双审）。
 * 查看 ops:system:staff:view；改 ops:system:staff:edit；授角色 ops:system:role:edit（L3，要 2FA 凭证）。
 * 不能停用 / 离职 / 重置自己；不是超级管理员的人动不了超级管理员；最后一位在职超管不能停用 / 离职。
 */
class StaffController
{
    public const MODULES = ['customer', 'partner', '*'];

    public const SCOPE_TYPES = ['all', 'companies', 'partners'];

    public function index(Request $request): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:staff:view');
        $q = DB::table('ops_staff')->orderBy('id');
        $status = (string) $request->query('status', '');
        if (in_array($status, ['active', 'disabled', 'left'], true)) {
            $q->where('status', $status);
        }
        $kw = trim((string) $request->query('q', ''));
        if ($kw !== '') {
            $q->where(fn ($w) => ctype_digit($kw) ? $w->where('linked_user_id', (int) $kw)->orWhere('id', (int) $kw) : $w->where('name', 'like', '%'.addcslashes($kw, '%_\\').'%'));
        }
        $rows = $q->limit(500)->get();
        $pending = DB::table('ops_role_changes')->where('status', 'pending')->where('subject_type', 'staff')->pluck('id', 'subject_id');
        $items = $rows->map(function ($s) use ($pending) {
            $p = Directory::profile($s);

            return $this->brief($s, $p) + ['pending_change_id' => isset($pending[$s->id]) ? (int) $pending[$s->id] : null];
        })->all();

        return Api::ok(['items' => $items, 'total' => count($items)]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:staff:view');
        $s = $this->staffOr404($id);
        $p = Directory::profile($s);
        $pending = DB::table('ops_role_changes')->where('status', 'pending')->where('subject_key', 'staff:'.$id)->value('id');

        return Api::ok($this->brief($s, $p) + [
            'perms' => $p['perms'],
            'scopes' => (object) $p['scopes'],
            'sod' => $p['is_super'] ? [] : SodChecker::check($p['perms']),
            'pending_change_id' => $pending === null ? null : (int) $pending,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:staff:edit');
        $v = $request->validate([
            'linked_user_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:500'],
            'expires_at' => ['nullable', 'date'],
        ]);
        $uid = (int) $v['linked_user_id'];
        if (DB::table('ops_staff')->where('linked_user_id', $uid)->exists()) {
            throw new OpsException('STAFF_EXISTS', '这个用户已经是员工（含停用 / 离职的，请在列表里启用）', 409);
        }
        $expires = $this->futureOrNull($v['expires_at'] ?? null);
        PlatformMembers::assertActive($uid); // FD8 F2：必须是平台企业的在职成员（不再能给不存在的 ID 预占员工身份）
        $id = (int) DB::table('ops_staff')->insertGetId([
            'linked_user_id' => $uid, 'name' => Directory::cleanName($v['name'], $uid), 'status' => 'active', 'expires_at' => $expires,
            'note' => $v['note'] ?? null, 'enrolled_via' => 'manual', 'roles_version' => 1, 'created_by' => $a['staff_id'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        StaffMap::write();
        Audit::log($request, 'ops.staff.create', 2, 'ops_staff', $id, ['linked_user_id' => $uid]);
        $s = Directory::staff($id);

        return Api::ok($this->brief($s, Directory::profile($s)), 'ok', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:staff:edit');
        $s = $this->staffOr404($id);
        $this->assertCanTouch($a, $s, false);
        $v = $request->validate([
            'name' => ['sometimes', 'string', 'max:64'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $upd = [];
        if (array_key_exists('name', $v)) {
            $upd['name'] = Directory::cleanName($v['name'], (int) $s->linked_user_id);
        }
        if (array_key_exists('note', $v)) {
            $upd['note'] = $v['note'];
        }
        if (array_key_exists('expires_at', $v)) {
            if ((int) $s->id === (int) $a['staff_id']) {
                throw new OpsException('SELF_FORBIDDEN', '不能给自己设置过期时间', 409);
            }
            $upd['expires_at'] = $this->futureOrNull($v['expires_at']);
        }
        if ($upd !== []) {
            DB::table('ops_staff')->where('id', $id)->update($upd + ['updated_at' => now()]);
            Audit::log($request, 'ops.staff.update', 2, 'ops_staff', $id, ['fields' => array_keys($upd)]);
        }
        $s = Directory::staff($id);

        return Api::ok($this->brief($s, Directory::profile($s)));
    }

    public function disable(Request $request, int $id): JsonResponse
    {
        return $this->setStatus($request, $id, 'disabled');
    }

    public function enable(Request $request, int $id): JsonResponse
    {
        return $this->setStatus($request, $id, 'active');
    }

    public function leave(Request $request, int $id): JsonResponse
    {
        return $this->setStatus($request, $id, 'left');
    }

    public function scopes(Request $request, int $id): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:staff:edit');
        $s = $this->staffOr404($id);
        $this->assertCanTouch($a, $s, false);
        $v = $request->validate([
            'scopes' => ['present', 'array', 'max:3'],
            'scopes.*.module' => ['required', 'string', 'in:'.implode(',', self::MODULES)],
            'scopes.*.type' => ['required', 'string', 'in:'.implode(',', self::SCOPE_TYPES)],
            'scopes.*.ids' => ['nullable', 'array', 'max:500'],
            'scopes.*.ids.*' => ['integer', 'min:1'],
            'scopes.*.expires_at' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        $rows = [];
        foreach ($v['scopes'] as $sc) {
            $type = $sc['type'];
            $ids = array_values(array_unique(array_map('intval', $sc['ids'] ?? [])));
            if (isset($rows[$sc['module']])) {
                throw new OpsException('VALIDATION_FAILED', '同一模块只能有一条数据范围', 422);
            }
            if ($type === 'companies' && $sc['module'] === 'partner' || $type === 'partners' && $sc['module'] === 'customer') {
                throw new OpsException('VALIDATION_FAILED', '模块与范围类型不匹配（客户模块按客户、伙伴模块按伙伴）', 422);
            }
            if ($type !== 'all' && $ids === []) {
                throw new OpsException('VALIDATION_FAILED', '指定客户 / 伙伴时至少选一个', 422);
            }
            $rows[$sc['module']] = [
                'staff_id' => $id, 'module' => $sc['module'], 'scope_type' => $type, 'ids' => json_encode($type === 'all' ? [] : $ids),
                'expires_at' => $this->futureOrNull($sc['expires_at'] ?? null), 'updated_by' => $a['staff_id'], 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::transaction(function () use ($id, $rows): void {
            DB::table('ops_data_scopes')->where('staff_id', $id)->delete();
            foreach ($rows as $r) {
                DB::table('ops_data_scopes')->insert($r);
            }
        });
        Audit::log($request, 'ops.staff.scopes', 2, 'ops_staff', $id, [
            'scopes' => array_values(array_map(fn ($r) => ['module' => $r['module'], 'type' => $r['scope_type'], 'count' => count(json_decode($r['ids'], true))], $rows)),
            'reason' => $v['reason'] ?? null,
        ]);

        return Api::ok(['scopes' => (object) Directory::scopes($id)]);
    }

    public function resetTwoFactor(Request $request, int $id, TwoFactorService $tfa): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:staff:edit');
        Actor::requireStepUp($request, $a);
        $s = $this->staffOr404($id);
        $this->assertCanTouch($a, $s, true);
        $tfa->reset($s);
        Audit::log($request, 'ops.staff.2fa_reset', 3, 'ops_staff', $id, ['reason' => mb_substr(trim((string) $request->input('reason', '')), 0, 200)]);

        return Api::ok(['totp_enabled' => false]);
    }

    public function submitRoles(Request $request, int $id, RoleChangeService $svc): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:role:edit');
        Actor::requireStepUp($request, $a);
        $v = $request->validate([
            'role_ids' => ['present', 'array', 'max:50'],
            'role_ids.*' => ['integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
            'sod_override_reason' => ['nullable', 'string', 'max:200'],
        ]);
        $c = $svc->submitStaffRoles($a, $id, $v['role_ids'], $v['note'] ?? null, $v['sod_override_reason'] ?? null);
        $p = json_decode((string) $c->payload, true);
        Audit::log($request, 'ops.role.change_submit', 3, 'ops_role_change', (int) $c->id, [
            'kind' => 'staff.roles', 'staff_id' => $id, 'before' => $p['before_role_ids'], 'after' => $p['role_ids'],
            'sod' => array_column($p['sod'], 'code'), 'sod_override' => $p['sod_override_reason'] !== null,
        ]);

        return Api::ok($svc->present($c, $a), 'ok', 201);
    }

    /** R18 / S13-2：登记或更正员工的证件。超级管理员提交，另一位超级管理员复核（roles/changes），要 2FA 凭证。证件号只在这一次请求里出现，库里只存摘要 */
    public function submitIdentity(Request $request, int $id, RoleChangeService $svc): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:role:edit');
        Actor::requireStepUp($request, $a);
        $v = $request->validate([
            'id_type' => ['required', 'string', 'in:'.implode(',', array_keys(\App\Rbac\Identity::TYPES))],
            'id_number' => ['required', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $c = $svc->submitIdentity($a, $id, $v['id_type'], $v['id_number'], $v['note'] ?? null);
        } catch (OpsException $e) {
            Audit::log($request, 'ops.staff.identity_submit', 3, 'ops_staff', $id, [], 'failure', $e->errorCode);
            throw $e;
        }
        Audit::log($request, 'ops.staff.identity_submit', 3, 'ops_role_change', (int) $c->id, ['kind' => 'staff.identity', 'staff_id' => $id,
            'hint' => json_decode((string) $c->payload, true)['hint'] ?? null]);

        return Api::ok($svc->present($c, $a), 'ok', 201);
    }

    // ------------------------------------------------------------------------------------------------

    private function setStatus(Request $request, int $id, string $status): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:staff:edit');
        $s = $this->staffOr404($id);
        $this->assertCanTouch($a, $s, true);
        $p = Directory::profile($s);
        if ($status !== 'active' && $p['is_super'] && $s->status === 'active' && Directory::activeSuperCount((int) $s->id) === 0) {
            throw new OpsException('LAST_SUPER', '这是最后一位在职的超级管理员，不能停用或离职', 409);
        }
        if ($s->status === 'left' && $status === 'active') {
            throw new OpsException('STAFF_LEFT', '已离职的员工不能直接启用；请重新走一遍授角色', 409);
        }
        $reason = mb_substr(trim((string) $request->input('reason', '')), 0, 200);
        DB::transaction(function () use ($s, $status): void {
            $upd = ['status' => $status, 'updated_at' => now()];
            if ($status === 'left') {
                // 离职：收回全部角色与数据范围、清 2FA；待审的授角色单作废（撤回）
                DB::table('ops_staff_roles')->where('staff_id', $s->id)->delete();
                DB::table('ops_data_scopes')->where('staff_id', $s->id)->delete();
                DB::table('ops_role_changes')->where('subject_key', 'staff:'.$s->id)->where('status', 'pending')
                    ->update(['status' => 'withdrawn', 'review_note' => '员工离职，系统撤回', 'reviewed_at' => now(), 'updated_at' => now()]);
                $upd += ['roles_version' => (int) $s->roles_version + 1, 'totp_secret' => null, 'totp_pending_secret' => null, 'totp_enabled_at' => null,
                    'totp_last_step' => null, 'totp_fail_count' => 0, 'totp_locked_until' => null];
            }
            DB::table('ops_staff')->where('id', $s->id)->update($upd);
        });
        StaffMap::write();
        Audit::log($request, 'ops.staff.'.($status === 'active' ? 'enable' : ($status === 'left' ? 'leave' : 'disable')), $status === 'active' ? 2 : 3,
            'ops_staff', $id, ['from' => $s->status, 'to' => $status, 'reason' => $reason === '' ? null : $reason]);
        $s = Directory::staff($id);

        return Api::ok($this->brief($s, Directory::profile($s)));
    }

    /** @param array<string, mixed> $a */
    private function assertCanTouch(array $a, object $s, bool $noSelf): void
    {
        if ($noSelf && (int) $s->id === (int) $a['staff_id']) {
            throw new OpsException('SELF_FORBIDDEN', '不能对自己做这个操作', 409);
        }
        if (! $a['is_super'] && Directory::holdsSuper((int) $s->id)) {
            throw new OpsException('SUPER_ONLY', '超级管理员只能由超级管理员管理', 403);
        }
    }

    private function staffOr404(int $id): object
    {
        $s = Directory::staff($id);
        if ($s === null) {
            throw new OpsException('STAFF_NOT_FOUND', '员工不存在', 404);
        }

        return $s;
    }

    private function futureOrNull(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $t = CarbonImmutable::parse((string) $v);
        if ($t->isPast()) {
            throw new OpsException('VALIDATION_FAILED', '过期时间必须晚于现在', 422);
        }

        return $t->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function brief(object $s, array $p): array
    {
        return [
            'id' => (int) $s->id,
            'linked_user_id' => (int) $s->linked_user_id,
            'name' => (string) $s->name,
            'status' => (string) $s->status,
            'active' => $p['active'],
            'inactive_reason' => $p['inactive_reason'],
            'expires_at' => Directory::iso($s->expires_at),
            'note' => $s->note,
            'roles' => $p['roles'],
            'is_super' => $p['is_super'],
            'totp_enabled' => $p['totp_enabled'],
            'enrolled_via' => (string) $s->enrolled_via,
            'identity' => \App\Rbac\Identity::present($s),
            'created_at' => Directory::iso($s->created_at),
        ];
    }
}
