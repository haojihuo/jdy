<?php

namespace App\Rbac;

use App\Support\OpsException;
use Illuminate\Support\Facades\DB;

/**
 * 角色变更双审（F2 / F4，X4 同形接口：product/admin-handoff/X4-双审组件.md）：
 *   role.create   新建角色（名称、说明、权限点）
 *   role.update   修改角色（名称、说明、权限点；基准 = ops_roles.version）
 *   role.delete   删除角色（内置角色不可删；通过时一并收回已授出的）
 *   staff.roles   给员工授 / 收角色（整组替换；基准 = ops_staff.roles_version；SoD block 级冲突要超管带原因强制）
 * 规则：复核人与提交人必须是不同员工（按 staff_id）；不能复核给自己授角色的单；涉及「超级管理员」角色的单只有超级管理员能提交和复核；
 * 同一对象同时只能有一张 pending；基准变了 → STALE_VERSION；超级管理员角色不能改不能删；不能收回最后一位在职超管的超管角色。
 */
final class RoleChangeService
{
    /**
     * @param  array<string, mixed>  $actor
     * @param  array{name: string, code?: ?string, description?: ?string, permissions: list<string>}  $data
     */
    public function submitCreate(array $actor, array $data, ?string $note): object
    {
        $perms = $this->validPerms($data['permissions']);
        $name = $this->cleanName($data['name']);
        $code = isset($data['code']) && $data['code'] !== null && $data['code'] !== '' ? (string) $data['code'] : null;
        if ($code !== null && preg_match('/^[a-z][a-z0-9_]{1,63}$/', $code) !== 1) {
            throw new OpsException('VALIDATION_FAILED', '角色编码只能是小写字母开头的字母、数字、下划线（2–64 位）', 422);
        }
        $this->assertNameFree($name, null);
        if ($code !== null && DB::table('ops_roles')->where('code', $code)->exists()) {
            throw new OpsException('ROLE_CODE_TAKEN', '角色编码已存在', 409);
        }
        $payload = ['name' => $name, 'code' => $code, 'description' => $this->cleanDesc($data['description'] ?? null), 'permissions' => $perms];

        return $this->insert($actor, 'role.create', 'role', null, 'role:new:'.mb_strtolower($name), $payload, null, '新建角色「'.$name.'」', $note);
    }

    /**
     * @param  array<string, mixed>  $actor
     * @param  array{name?: ?string, description?: ?string, permissions?: ?list<string>}  $data
     */
    public function submitUpdate(array $actor, int $roleId, array $data, ?string $note): object
    {
        $role = $this->role($roleId);
        if ($role->code === BuiltinRoles::SUPER) {
            throw new OpsException('ROLE_LOCKED', '「超级管理员」永远拥有全部权限点，不能修改', 409);
        }
        $payload = [];
        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $name = $this->cleanName($data['name']);
            if ($name !== $role->name) {
                $this->assertNameFree($name, $roleId);
                $payload['name'] = $name;
            }
        }
        if (array_key_exists('description', $data) && $data['description'] !== null) {
            $desc = $this->cleanDesc($data['description']);
            if ($desc !== $role->description) {
                $payload['description'] = $desc;
            }
        }
        if (array_key_exists('permissions', $data) && $data['permissions'] !== null) {
            $perms = $this->validPerms($data['permissions']);
            if ($perms !== Directory::rolePerms($role)) {
                $payload['permissions'] = $perms;
            }
        }
        if ($payload === []) {
            throw new OpsException('NO_CHANGE', '没有任何改动', 422);
        }

        return $this->insert($actor, 'role.update', 'role', $roleId, 'role:'.$roleId, $payload, (int) $role->version, '修改角色「'.$role->name.'」', $note);
    }

    /** @param array<string, mixed> $actor */
    public function submitDelete(array $actor, int $roleId, ?string $note): object
    {
        $role = $this->role($roleId);
        if ($role->builtin) {
            throw new OpsException('ROLE_BUILTIN', '内置角色不能删除（可以修改它的权限点）', 409);
        }

        return $this->insert($actor, 'role.delete', 'role', $roleId, 'role:'.$roleId, ['name' => $role->name], (int) $role->version, '删除角色「'.$role->name.'」', $note);
    }

    /**
     * @param  array<string, mixed>  $actor
     * @param  list<int>  $roleIds
     */
    public function submitStaffRoles(array $actor, int $staffId, array $roleIds, ?string $note, ?string $sodOverride): object
    {
        $staff = Directory::staff($staffId);
        if ($staff === null) {
            throw new OpsException('STAFF_NOT_FOUND', '员工不存在', 404);
        }
        if ($staff->status === 'left') {
            throw new OpsException('STAFF_LEFT', '已离职的员工不能再授角色', 409);
        }
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        sort($roleIds);
        $found = DB::table('ops_roles')->whereIn('id', $roleIds)->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (count($found) !== count($roleIds)) {
            throw new OpsException('ROLE_NOT_FOUND', '有角色不存在：'.implode('、', array_diff($roleIds, $found)), 422);
        }
        $before = Directory::roleIdsOf($staffId);
        if ($before === $roleIds) {
            throw new OpsException('NO_CHANGE', '角色没有变化', 422);
        }
        $super = Directory::superRoleId();
        $touchesSuper = in_array($super, $before, true) !== in_array($super, $roleIds, true);
        if ($touchesSuper && ! $actor['is_super']) {
            throw new OpsException('SUPER_ONLY', '授予或收回「超级管理员」只能由超级管理员提交', 403);
        }
        if (in_array($super, $before, true) && ! in_array($super, $roleIds, true) && Directory::activeSuperCount($staffId) === 0) {
            throw new OpsException('LAST_SUPER', '这是最后一位在职的超级管理员，不能收回', 409);
        }
        $conflicts = SodChecker::checkRoles($roleIds);
        $override = $sodOverride === null ? null : trim($sodOverride);
        if (SodChecker::blocked($conflicts)) {
            if (! $actor['is_super'] || $override === null || mb_strlen($override) < 2 || mb_strlen($override) > 200) {
                throw new OpsException('SOD_BLOCKED', '这组角色触发了职责分离禁止规则；只有超级管理员可以填写原因（2–200 字）强制提交', 422, ['conflicts' => $conflicts]);
            }
        } else {
            $override = null;
        }
        $payload = ['role_ids' => $roleIds, 'before_role_ids' => $before, 'sod' => $conflicts, 'sod_override_reason' => $override];

        return $this->insert($actor, 'staff.roles', 'staff', $staffId, 'staff:'.$staffId, $payload, (int) $staff->roles_version,
            '调整员工「'.$staff->name.'」的角色', $note);
    }

    /** @param array<string, mixed> $actor */
    public function approve(array $actor, int $id, ?string $note): object
    {
        return DB::transaction(function () use ($actor, $id, $note) {
            $c = $this->lockPending($id);
            if ($this->sameStaff($c, $actor)) {
                throw new OpsException('TWO_PERSON_REQUIRED', '不能复核自己提交的，请另一位员工复核', 403);
            }
            $p = json_decode((string) $c->payload, true);
            if ($c->kind === 'staff.roles') {
                if ((int) $c->subject_id === (int) $actor['staff_id']) {
                    throw new OpsException('SELF_GRANT_FORBIDDEN', '不能复核给自己调整角色的单子', 403);
                }
                $super = Directory::superRoleId();
                $touchesSuper = in_array($super, $p['before_role_ids'], true) !== in_array($super, $p['role_ids'], true);
                if ($touchesSuper && ! $actor['is_super']) {
                    throw new OpsException('SUPER_ONLY', '涉及「超级管理员」的单子只能由另一位超级管理员复核', 403);
                }
                $staff = DB::table('ops_staff')->where('id', $c->subject_id)->lockForUpdate()->first();
                if ($staff === null || $staff->status === 'left') {
                    throw new OpsException('STALE_VERSION', '员工已不存在或已离职，请拒绝这张单', 409);
                }
                if ((int) $staff->roles_version !== (int) $c->base_version) {
                    throw new OpsException('STALE_VERSION', '提交后这位员工的角色已被改过，请拒绝后由提交人重新提交', 409);
                }
                if (in_array($super, $p['before_role_ids'], true) && ! in_array($super, $p['role_ids'], true) && Directory::activeSuperCount((int) $staff->id) === 0) {
                    throw new OpsException('LAST_SUPER', '这是最后一位在职的超级管理员，不能收回', 409);
                }
                $existing = DB::table('ops_roles')->whereIn('id', $p['role_ids'])->pluck('id')->map(fn ($v) => (int) $v)->all();
                if (count($existing) !== count($p['role_ids'])) {
                    throw new OpsException('STALE_VERSION', '单子里的角色已被删除，请拒绝后重新提交', 409);
                }
                $conflicts = SodChecker::checkRoles($p['role_ids']);
                if (SodChecker::blocked($conflicts) && empty($p['sod_override_reason'])) {
                    throw new OpsException('SOD_BLOCKED', '这组角色现在触发了职责分离禁止规则，请拒绝', 409, ['conflicts' => $conflicts]);
                }
                DB::table('ops_staff_roles')->where('staff_id', $staff->id)->delete();
                foreach ($p['role_ids'] as $rid) {
                    DB::table('ops_staff_roles')->insert(['staff_id' => $staff->id, 'role_id' => $rid, 'granted_by' => $actor['staff_id'], 'change_id' => $c->id, 'created_at' => now()]);
                }
                DB::table('ops_staff')->where('id', $staff->id)->update(['roles_version' => (int) $staff->roles_version + 1, 'updated_at' => now()]);
            } elseif ($c->kind === 'role.create') {
                $this->assertNameFree($p['name'], null);
                if ($p['code'] !== null && DB::table('ops_roles')->where('code', $p['code'])->exists()) {
                    throw new OpsException('ROLE_CODE_TAKEN', '角色编码已被占用，请拒绝', 409);
                }
                $rid = (int) DB::table('ops_roles')->insertGetId([
                    'code' => $p['code'], 'name' => $p['name'], 'description' => $p['description'], 'builtin' => false, 'version' => 1,
                    'created_by' => $c->requested_by_staff_id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->writePerms($rid, $this->validPerms($p['permissions']));
                DB::table('ops_role_changes')->where('id', $c->id)->update(['subject_id' => $rid]);
            } else {
                $role = DB::table('ops_roles')->where('id', $c->subject_id)->lockForUpdate()->first();
                if ($role === null || (int) $role->version !== (int) $c->base_version) {
                    throw new OpsException('STALE_VERSION', '提交后这个角色已被改过或删除，请拒绝后由提交人重新提交', 409);
                }
                if ($c->kind === 'role.update') {
                    $upd = ['version' => (int) $role->version + 1, 'updated_at' => now()];
                    if (isset($p['name'])) {
                        $this->assertNameFree($p['name'], (int) $role->id);
                        $upd['name'] = $p['name'];
                    }
                    if (array_key_exists('description', $p)) {
                        $upd['description'] = $p['description'];
                    }
                    DB::table('ops_roles')->where('id', $role->id)->update($upd);
                    if (isset($p['permissions'])) {
                        $this->writePerms((int) $role->id, $this->validPerms($p['permissions']));
                    }
                } else { // role.delete
                    $holders = DB::table('ops_staff_roles')->where('role_id', $role->id)->pluck('staff_id')->all();
                    DB::table('ops_staff_roles')->where('role_id', $role->id)->delete();
                    DB::table('ops_role_permissions')->where('role_id', $role->id)->delete();
                    DB::table('ops_roles')->where('id', $role->id)->delete();
                    foreach ($holders as $sid) {
                        DB::table('ops_staff')->where('id', $sid)->increment('roles_version');
                    }
                }
            }
            $this->close($c, 'approved', $actor, $note);

            return $this->find($id);
        });
    }

    /** @param array<string, mixed> $actor */
    public function reject(array $actor, int $id, string $reason): object
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new OpsException('REASON_REQUIRED', '拒绝必须写原因', 422);
        }

        return DB::transaction(function () use ($actor, $id, $reason) {
            $c = $this->lockPending($id);
            if ($this->sameStaff($c, $actor)) {
                throw new OpsException('TWO_PERSON_REQUIRED', '不能复核自己提交的；不想要了请撤回', 403);
            }
            $this->close($c, 'rejected', $actor, $reason);

            return $this->find($id);
        });
    }

    /** @param array<string, mixed> $actor */
    public function withdraw(array $actor, int $id, ?string $reason): object
    {
        return DB::transaction(function () use ($actor, $id, $reason) {
            $c = $this->lockPending($id);
            if (! $this->sameStaff($c, $actor)) {
                throw new OpsException('NOT_REQUESTER', '只能撤回自己提交的单子', 403);
            }
            $this->close($c, 'withdrawn', $actor, $reason);

            return $this->find($id);
        });
    }

    public function find(int $id): object
    {
        $c = DB::table('ops_role_changes')->where('id', $id)->first();
        if ($c === null) {
            throw new OpsException('CHANGE_NOT_FOUND', '没有这张单', 404);
        }

        return $c;
    }

    /**
     * X4 ReviewChange 形状。
     *
     * @param  array<string, mixed>|null  $actor
     * @return array<string, mixed>
     */
    public function present(object $c, ?array $actor): array
    {
        $p = (array) json_decode((string) $c->payload, true);
        $mine = $actor !== null && $this->sameStaff($c, $actor);
        $pending = $c->status === 'pending';

        return [
            'id' => (int) $c->id,
            'kind' => (string) $c->kind,
            'status' => (string) $c->status,
            'title' => (string) $c->title,
            'summary' => $this->summary($c, $p),
            'effect' => $this->effect($c),
            'subject' => ['type' => (string) $c->subject_type, 'id' => $c->subject_id === null ? null : (string) $c->subject_id, 'label' => $this->subjectLabel($c, $p)],
            'note' => $c->note,
            'requested_by' => (int) $c->requested_by,
            'requested_by_staff_id' => $c->requested_by_staff_id === null ? null : (int) $c->requested_by_staff_id,
            'requested_by_name' => $c->requested_by_name,
            'requested_at' => Directory::iso($c->created_at),
            'requested_by_me' => $mine,
            'reviewed_by' => $c->reviewed_by === null ? null : (int) $c->reviewed_by,
            'reviewed_by_staff_id' => $c->reviewed_by_staff_id === null ? null : (int) $c->reviewed_by_staff_id,
            'reviewed_by_name' => $c->reviewed_by_name,
            'reviewed_at' => Directory::iso($c->reviewed_at),
            'review_note' => $c->review_note,
            'diff' => $pending ? $this->diff($c, $p) : $this->historyDiff($c, $p),
            'actions' => [
                'approve' => $pending && ! $mine && $actor !== null && $actor['active'] && ($actor['is_super'] || in_array('ops:system:role:approve', $actor['perms'], true)),
                'reject' => $pending && ! $mine && $actor !== null && $actor['active'] && ($actor['is_super'] || in_array('ops:system:role:approve', $actor['perms'], true)),
                'withdraw' => $pending && $mine,
            ],
            'meta' => ['sod' => $p['sod'] ?? [], 'sod_override_reason' => $p['sod_override_reason'] ?? null],
        ];
    }

    // ------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $actor @param array<string, mixed> $payload */
    private function insert(array $actor, string $kind, string $subjectType, ?int $subjectId, string $subjectKey, array $payload, ?int $base, string $title, ?string $note): object
    {
        return DB::transaction(function () use ($actor, $kind, $subjectType, $subjectId, $subjectKey, $payload, $base, $title, $note) {
            $pending = DB::table('ops_role_changes')->where('subject_key', $subjectKey)->where('status', 'pending')->lockForUpdate()->first();
            if ($pending !== null) {
                throw new OpsException('CHANGE_PENDING', '这个对象已有一张待复核的单（#'.$pending->id.'），请先处理', 409, ['change_id' => (int) $pending->id]);
            }
            $id = (int) DB::table('ops_role_changes')->insertGetId([
                'kind' => $kind, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'subject_key' => mb_substr($subjectKey, 0, 64),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'base_version' => $base, 'status' => 'pending',
                'title' => mb_substr($title, 0, 200), 'note' => $note === null ? null : mb_substr(trim($note), 0, 500),
                'requested_by' => (int) $actor['user_id'], 'requested_by_staff_id' => (int) $actor['staff_id'], 'requested_by_name' => $actor['name'],
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->find($id);
        });
    }

    private function lockPending(int $id): object
    {
        $c = DB::table('ops_role_changes')->where('id', $id)->lockForUpdate()->first();
        if ($c === null) {
            throw new OpsException('CHANGE_NOT_FOUND', '没有这张单', 404);
        }
        if ($c->status !== 'pending') {
            throw new OpsException('CHANGE_NOT_PENDING', '这张单已经处理过了', 409);
        }

        return $c;
    }

    /** @param array<string, mixed> $actor */
    private function close(object $c, string $status, array $actor, ?string $note): void
    {
        DB::table('ops_role_changes')->where('id', $c->id)->update([
            'status' => $status, 'reviewed_by' => (int) $actor['user_id'], 'reviewed_by_staff_id' => (int) $actor['staff_id'],
            'reviewed_by_name' => $actor['name'], 'review_note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500),
            'reviewed_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 同一员工（按 staff_id；老单子没有 staff_id 时按 user_id，兼容） @param array<string, mixed> $actor */
    private function sameStaff(object $c, array $actor): bool
    {
        if ($c->requested_by_staff_id !== null && (int) $c->requested_by_staff_id > 0) {
            return (int) $c->requested_by_staff_id === (int) $actor['staff_id'];
        }

        return (int) $c->requested_by === (int) $actor['user_id'];
    }

    private function role(int $id): object
    {
        $r = DB::table('ops_roles')->where('id', $id)->first();
        if ($r === null) {
            throw new OpsException('ROLE_NOT_FOUND', '角色不存在', 404);
        }

        return $r;
    }

    /** @param list<string> $perms */
    private function writePerms(int $roleId, array $perms): void
    {
        DB::table('ops_role_permissions')->where('role_id', $roleId)->delete();
        foreach (array_chunk(array_map(fn ($k) => ['role_id' => $roleId, 'perm_key' => $k], $perms), 200) as $chunk) {
            DB::table('ops_role_permissions')->insert($chunk);
        }
    }

    /** @param mixed $perms @return list<string> */
    private function validPerms(mixed $perms): array
    {
        if (! is_array($perms)) {
            throw new OpsException('VALIDATION_FAILED', 'permissions 必须是权限点数组', 422);
        }
        $perms = array_values(array_unique(array_filter($perms, 'is_string')));
        $unknown = array_values(array_filter($perms, fn ($p) => ! Catalog::exists($p)));
        if ($unknown !== []) {
            throw new OpsException('UNKNOWN_PERMISSION', '有不存在的权限点', 422, ['unknown' => array_slice($unknown, 0, 20)]);
        }
        sort($perms);

        return $perms;
    }

    private function cleanName(mixed $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', (string) $name));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new OpsException('VALIDATION_FAILED', '角色名称 1–64 字', 422);
        }

        return $name;
    }

    private function cleanDesc(mixed $d): ?string
    {
        $d = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', (string) $d));

        return $d === '' ? null : mb_substr($d, 0, 500);
    }

    private function assertNameFree(string $name, ?int $exceptId): void
    {
        $q = DB::table('ops_roles')->where('name', $name);
        if ($exceptId !== null) {
            $q->where('id', '<>', $exceptId);
        }
        if ($q->exists()) {
            throw new OpsException('ROLE_NAME_TAKEN', '已有同名角色', 409);
        }
    }

    /** @param array<string, mixed> $p */
    private function subjectLabel(object $c, array $p): string
    {
        if ($c->subject_type === 'staff') {
            return (string) (DB::table('ops_staff')->where('id', $c->subject_id)->value('name') ?? ('员工 #'.$c->subject_id));
        }

        return (string) ($p['name'] ?? DB::table('ops_roles')->where('id', $c->subject_id)->value('name') ?? ('角色 #'.$c->subject_id));
    }

    /** @param array<string, mixed> $p */
    private function summary(object $c, array $p): string
    {
        return match ($c->kind) {
            'role.create' => '权限点 '.count($p['permissions'] ?? []).' 个',
            'role.delete' => '已授出 '.DB::table('ops_staff_roles')->where('role_id', $c->subject_id)->count().' 人，通过后一并收回',
            'staff.roles' => '角色 '.count($p['before_role_ids'] ?? []).' → '.count($p['role_ids'] ?? []).' 个'
                .(($p['sod'] ?? []) !== [] ? '；职责分离提示 '.count($p['sod']).' 条' : '')
                .(! empty($p['sod_override_reason']) ? '（超管强制：'.$p['sod_override_reason'].'）' : ''),
            default => isset($p['permissions']) ? '含权限点调整' : '名称 / 说明调整',
        };
    }

    private function effect(object $c): string
    {
        return match ($c->kind) {
            'role.create' => '通过后新建角色，之后可以授给员工。',
            'role.delete' => '通过后删除角色，持有它的员工立即失去其中的权限点（网关最长 30 秒后生效）。',
            'staff.roles' => '通过后立即替换这位员工的全部角色（网关最长 30 秒后生效）。',
            default => '通过后立即生效：持有这个角色的员工权限随之变化（网关最长 30 秒后生效）。',
        };
    }

    /** @param array<string, mixed> $p @return list<array<string, mixed>> */
    private function diff(object $c, array $p): array
    {
        $names = fn (array $ids) => array_values(array_map(fn ($id) => (string) (DB::table('ops_roles')->where('id', $id)->value('name') ?? '#'.$id), $ids));
        switch ($c->kind) {
            case 'role.create':
                return [
                    ['key' => 'name', 'label' => '名称', 'kind' => 'value', 'before' => null, 'after' => $p['name']],
                    ['key' => 'description', 'label' => '说明', 'kind' => 'value', 'before' => null, 'after' => $p['description']],
                    ['key' => 'permissions', 'label' => '权限点', 'kind' => 'list', 'before' => [], 'after' => $p['permissions']],
                ];
            case 'role.update':
                $role = DB::table('ops_roles')->where('id', $c->subject_id)->first();
                $out = [];
                if ($role !== null && isset($p['name'])) {
                    $out[] = ['key' => 'name', 'label' => '名称', 'kind' => 'value', 'before' => $role->name, 'after' => $p['name']];
                }
                if ($role !== null && array_key_exists('description', $p)) {
                    $out[] = ['key' => 'description', 'label' => '说明', 'kind' => 'value', 'before' => $role->description, 'after' => $p['description']];
                }
                if ($role !== null && isset($p['permissions'])) {
                    $out[] = ['key' => 'permissions', 'label' => '权限点', 'kind' => 'list', 'before' => Directory::rolePerms($role), 'after' => $p['permissions']];
                }

                return $out;
            case 'role.delete':
                return [['key' => 'role', 'label' => '角色', 'kind' => 'value', 'before' => $p['name'] ?? null, 'after' => null]];
            default:
                return [['key' => 'roles', 'label' => '角色', 'kind' => 'list', 'before' => $names($p['before_role_ids'] ?? []), 'after' => $names($p['role_ids'] ?? [])]];
        }
    }

    /** 历史单：只给能从单子本身复原的部分 @param array<string, mixed> $p @return list<array<string, mixed>> */
    private function historyDiff(object $c, array $p): array
    {
        return match ($c->kind) {
            'role.create' => [['key' => 'permissions', 'label' => '权限点', 'kind' => 'list', 'before' => [], 'after' => $p['permissions'] ?? []]],
            'staff.roles' => $this->diff($c, $p),
            default => [],
        };
    }
}
