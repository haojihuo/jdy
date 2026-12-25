<?php

namespace App\Support\Jdy2\TryRun;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;

/** 客户真实企业：哪些部门没负责人、系统给几个人开通了。只读，只给编号和数量，不给人名、部门名。 */
final class OrgGaps
{
    public function __construct(private readonly TenantConnectionManager $tenants) {}

    /** @return array{departments: list<array{id: int, parent_id: ?int, has_head: bool, members: int}>, access_members: ?int} */
    public function read(int $companyId, ?int $systemId): array
    {
        $this->tenants->configureMysql($companyId);
        $db = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $n = $db->table('org_user_dept as ud')->join('iam_user as u', 'u.id', '=', 'ud.iam_user_id')
            ->where('ud.company_id', $companyId)->whereNull('u.deleted_at')->where('u.employment_status', 1)
            ->groupBy('ud.dept_id')->selectRaw('ud.dept_id, count(distinct ud.iam_user_id) as members, max(ud.is_dept_head) as head')->get()->keyBy('dept_id');
        $depts = $db->table('org_dept')->where('company_id', $companyId)->whereNull('deleted_at')->where('status', 1)->orderBy('id')->get(['id', 'parent_id']);

        return [
            'departments' => $depts->map(static fn ($d): array => ['id' => (int) $d->id, 'parent_id' => $d->parent_id === null ? null : (int) $d->parent_id,
                'has_head' => (bool) ($n[$d->id]->head ?? false), 'members' => (int) ($n[$d->id]->members ?? 0)])->values()->all(),
            'access_members' => $systemId === null ? null : $db->table('sys_app_access_member')->where('company_id', $companyId)
                ->where('system_app_id', $systemId)->where('status', 1)->count(),
        ];
    }
}
