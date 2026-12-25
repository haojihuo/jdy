<?php

namespace App\Support\Jdy2\TryRun;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** 往试用间里放测试部门、测试员工，再把系统开通给他们。一律普通员工；没有平台账号，没有手机号。 */
final class TryRunStaff
{
    public function __construct(private readonly TenantConnectionManager $tenants) {}

    /**
     * @param  list<array{code: string, name: string, parent: ?string}>  $departments  上级要写在下级前面
     * @param  list<array{user_id: int, name: string, dept: string, heads?: list<string>}>  $people
     * @return array{departments: array<string, int>, people: array<int, int>}
     */
    public function place(TryRunRoom $room, array $departments, array $people): array
    {
        $depts = [];
        foreach ($departments as $i => $d) {
            if (isset($depts[$d['code']]) || ($d['parent'] !== null && ! isset($depts[$d['parent']]))) {
                throw new TryRunRefused('TRYRUN_STAFF_INVALID', '部门代号重复，或者上级没写在前面', 422);
            }
            $depts[$d['code']] = $room->deptId($i);
        }
        $ids = [];
        foreach ($people as $p) {
            $uid = (int) $p['user_id'];
            if (! $room->owns($uid)) {
                throw new TryRunRefused('TRYRUN_USER_NOT_ALLOWED', '有编号不是这一次试用的测试员工', 422);
            }
            foreach ([$p['dept'], ...($p['heads'] ?? [])] as $code) {
                if (isset($ids[$uid]) || ! isset($depts[$code])) {
                    throw new TryRunRefused('TRYRUN_STAFF_INVALID', '员工重复，或者部门代号对不上', 422);
                }
            }
            $ids[$uid] = $room->iamId($uid);
        }

        $db = $this->tenant($room);
        $db->transaction(function () use ($db, $room, $departments, $people, $depts, $ids): void {
            $cid = $room->companyId;
            $now = now();
            if ($db->table('iam_user')->whereIn('user_id', array_keys($ids))->exists() || $db->table('org_dept')->whereIn('id', array_values($depts))->exists()) {
                throw new TryRunRefused('TRYRUN_STAFF_EXISTS', '这间已经放过测试员工了');
            }
            $root = $db->table('org_dept')->where('company_id', $cid)->whereNull('parent_id')->whereNull('deleted_at')->first();
            if ($root === null) {
                throw new TryRunRefused('TRYRUN_ROOM_NOT_READY', '试用间没有根部门');
            }
            $at = ['' => ['id' => (int) $root->id, 'path' => (string) $root->path, 'depth' => (int) $root->depth]];
            foreach ($departments as $i => $d) {
                $up = $at[$d['parent'] ?? ''];
                $id = $depts[$d['code']];
                $at[$d['code']] = ['id' => $id, 'path' => rtrim($up['path'], '/').'/'.$id.'/', 'depth' => $up['depth'] + 1];
                $db->table('org_dept')->insert(['id' => $id, 'company_id' => $cid, 'parent_id' => $up['id'], 'name' => $d['name'], 'sort_order' => $i, 'status' => 1,
                    'path' => $at[$d['code']]['path'], 'depth' => $at[$d['code']]['depth'], 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ($people as $p) {
                $iam = $ids[(int) $p['user_id']];
                $db->table('iam_user')->insert(['id' => $iam, 'company_id' => $cid, 'user_id' => (int) $p['user_id'], 'display_name' => $p['name'], 'permission_level' => 'employee',
                    'primary_dept_id' => $depts[$p['dept']], 'employment_status' => 1, 'remark' => 'jdy2-tryrun', 'created_at' => $now, 'updated_at' => $now]);
                foreach (array_unique([$p['dept'], ...($p['heads'] ?? [])]) as $code) {
                    $db->table('org_user_dept')->insert(['company_id' => $cid, 'iam_user_id' => $iam, 'dept_id' => $depts[$code], 'is_primary' => $code === $p['dept'],
                        'is_dept_head' => in_array($code, $p['heads'] ?? [], true), 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        });

        return ['departments' => $depts, 'people' => $ids];
    }

    /**
     * 直接写开通记录：测试员工在用户服务里没有账号，走不了平常的成员接口。
     *
     * @param  list<int>  $userIds
     * @return int 这次新写了几行；重复调回 0
     */
    public function open(TryRunRoom $room, int $systemId, array $userIds): int
    {
        $userIds = array_values(array_unique($userIds));
        foreach ($userIds as $uid) {
            if (! $room->owns($uid)) {
                throw new TryRunRefused('TRYRUN_USER_NOT_ALLOWED', '有编号不是这一次试用的测试员工', 422);
            }
        }
        $db = $this->tenant($room);

        return $db->transaction(function () use ($db, $room, $systemId, $userIds): int {
            $cid = $room->companyId;
            if (! $db->table('system_apps')->where('id', $systemId)->exists()) {
                throw new TryRunRefused('TRYRUN_SYSTEM_NOT_FOUND', '试用间里没有这个系统', 422);
            }
            $iam = $db->table('iam_user')->where('company_id', $cid)->whereIn('user_id', $userIds)->where('permission_level', 'employee')->where('employment_status', 1)
                ->whereNull('deleted_at')->pluck('id')->map(static fn ($v) => (int) $v)->all();
            if (count($iam) !== count($userIds)) {
                throw new TryRunRefused('TRYRUN_USER_NOT_ALLOWED', '有人不在试用间里，或者不是普通员工', 422);
            }
            $has = $db->table('sys_app_access_member')->where('company_id', $cid)->where('system_app_id', $systemId)->whereIn('iam_user_id', $iam)
                ->lockForUpdate()->pluck('iam_user_id')->map(static fn ($v) => (int) $v)->all();
            $new = array_values(array_diff($iam, $has));
            $db->table('sys_app_access_member')->insert(array_map(static fn (int $id): array => ['company_id' => $cid, 'system_app_id' => $systemId, 'iam_user_id' => $id,
                'status' => 1, 'granted_by' => null, 'created_at' => now(), 'updated_at' => now()], $new));

            return count($new);
        });
    }

    private function tenant(TryRunRoom $room): Connection
    {
        $this->tenants->configureMysql($room->companyId);

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
    }
}
