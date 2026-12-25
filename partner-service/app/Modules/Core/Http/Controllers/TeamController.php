<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\CompanyDirectory;
use App\Modules\Core\Services\Rules;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 团队分工（pt_company_staff）：PARTNER_ADMIN / COOP_MANAGER / DELEGATE_STAFF / FINANCE。超管默认全部，不落表。
 * 查看：任一团队角色；增删：超管或伙伴事务管理员；只有超管能指派 / 撤销 PARTNER_ADMIN 和 FINANCE。
 */
class TeamController extends CoreController
{
    public function __construct(private readonly AuditLogger $audit, private readonly CompanyDirectory $companies) {}

    public function index(Request $request): JsonResponse
    {
        $this->subject($request);
        $this->staff($request);

        $rows = DB::table('pt_company_staff')->where('company_id', $this->cid($request))->orderBy('user_id')->orderBy('role')->get(['id', 'user_id', 'role', 'display_name', 'created_by', 'created_at']);
        $supers = $this->companies->superAdmins($this->cid($request));
        // J 前端形状：按人聚合 {user_id, roles[], locked}；超管行 locked=true（拥有全部分工，不可移出）
        $members = [];
        foreach ($supers as $u) {
            $uid = (int) (is_array($u) ? ($u['user_id'] ?? $u['id'] ?? 0) : $u);
            if ($uid > 0) {
                $members[$uid] = ['user_id' => $uid, 'display_name' => is_array($u) ? ($u['name'] ?? null) : null, 'roles' => ['SUPER_ADMIN', ...Rules::STAFF_ROLES], 'locked' => true];
            }
        }
        foreach ($rows as $r) {
            $uid = (int) $r->user_id;
            if (isset($members[$uid]) && $members[$uid]['locked']) {
                continue;
            }
            $members[$uid] ??= ['user_id' => $uid, 'display_name' => $r->display_name, 'roles' => [], 'locked' => false];
            $members[$uid]['roles'][] = (string) $r->role;
        }

        return Api::ok([
            'members' => array_values($members),
            'items' => $rows,
            'super_admins' => $supers,
            'roles' => Rules::STAFF_ROLES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->subject($request);
        $this->staff($request, 'PARTNER_ADMIN');
        if ($request->has('roles') && ! $request->has('role')) {
            // J 前端 {user_id, roles[]}：等同 PUT /team/{userId}
            return $this->update($request, (int) $request->input('user_id'));
        }
        $data = $request->validate(['user_id' => 'required|integer|min:1', 'role' => 'required|string|in:'.implode(',', Rules::STAFF_ROLES), 'display_name' => 'nullable|string|max:64']);
        $this->ownerOnly($request, $data['role']);
        if ($this->companies->isMember($this->cid($request), (int) $data['user_id']) === false) {
            throw PartnerException::validation(['user_id' => ['不是本企业的在职成员']]);
        }
        DB::table('pt_company_staff')->insertOrIgnore([
            'company_id' => $this->cid($request), 'user_id' => (int) $data['user_id'], 'role' => $data['role'], 'display_name' => $data['display_name'] ?? null,
            'created_by' => $this->uid($request), 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(\App\Modules\Core\Services\MenuNotifier::class)->companyChanged($this->cid($request)); // 分工变了，菜单跟着变
        $this->audit->log($request, 'team.add', 'staff', $data['user_id'], null, $data);

        return Api::ok(['items' => DB::table('pt_company_staff')->where('company_id', $this->cid($request))->where('user_id', $data['user_id'])->get()], 'ok', 201);
    }

    /** PUT /team/{userId} {roles[]}：整体替换此人的分工（J 前端）。指派 / 撤销 PARTNER_ADMIN、FINANCE 只有超管能做 */
    public function update(Request $request, int $userId): JsonResponse
    {
        $this->subject($request);
        $this->staff($request, 'PARTNER_ADMIN');
        $roles = array_values(array_unique($request->validate(['roles' => 'present|array', 'roles.*' => 'string|in:'.implode(',', Rules::STAFF_ROLES), 'display_name' => 'nullable|string|max:64'])['roles']));
        $cid = $this->cid($request);
        $before = DB::table('pt_company_staff')->where('company_id', $cid)->where('user_id', $userId)->pluck('role')->all();
        foreach (array_merge(array_diff($roles, $before), array_diff($before, $roles)) as $changed) {
            $this->ownerOnly($request, (string) $changed);
        }
        if ($roles !== [] && $this->companies->isMember($cid, $userId) === false) {
            throw PartnerException::validation(['user_id' => ['不是本企业的在职成员']]);
        }
        DB::transaction(function () use ($cid, $userId, $roles, $request) {
            DB::table('pt_company_staff')->where('company_id', $cid)->where('user_id', $userId)->whereNotIn('role', $roles ?: ['-'])->delete();
            foreach ($roles as $role) {
                DB::table('pt_company_staff')->insertOrIgnore(['company_id' => $cid, 'user_id' => $userId, 'role' => $role, 'display_name' => $request->input('display_name'), 'created_by' => $this->uid($request), 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        app(\App\Modules\Core\Services\MenuNotifier::class)->companyChanged($this->cid($request)); // 分工变了，菜单跟着变
        $this->audit->log($request, 'team.update', 'staff', $userId, $before, $roles);

        return Api::ok(['user_id' => $userId, 'roles' => $roles]);
    }

    /** DELETE /team/{userId}：移出此人的全部分工 */
    public function destroy(Request $request, int $userId): JsonResponse
    {
        $this->subject($request);
        $this->staff($request, 'PARTNER_ADMIN');
        $rows = DB::table('pt_company_staff')->where('company_id', $this->cid($request))->where('user_id', $userId)->get();
        if ($rows->isEmpty()) {
            throw PartnerException::notFound('团队成员不存在');
        }
        foreach ($rows as $row) {
            $this->ownerOnly($request, (string) $row->role);
        }
        DB::table('pt_company_staff')->where('company_id', $this->cid($request))->where('user_id', $userId)->delete();
        app(\App\Modules\Core\Services\MenuNotifier::class)->companyChanged($this->cid($request)); // 分工变了，菜单跟着变
        $this->audit->log($request, 'team.remove', 'staff', $userId, $rows->pluck('role')->all(), null);

        return Api::ok(null);
    }

    private function ownerOnly(Request $request, string $role): void
    {
        if (in_array($role, ['PARTNER_ADMIN', 'FINANCE'], true) && ! in_array('SUPER_ADMIN', (array) $request->attributes->get('partner_staff_roles', []), true)) {
            throw PartnerException::staffForbidden('只有企业超级管理员能指派伙伴事务管理员和财务');
        }
    }
}
