<?php

namespace App\Http\Controllers;

use App\Rbac\Catalog;
use App\Rbac\Directory;
use App\Rbac\StaffMap;
use App\Support\Api;
use App\TwoFactor\VerifyToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 内部接口（不经网关对外）：
 *   GET  /internal/ops/staff/resolve?user_id=&company_id=&role=&name=   网关 ops.perm 用（X-Ops-Gateway-Token）：员工画像 + 菜单（F5）
 *   GET  /internal/ops/staff/check?user_id=&perm=                       业务服务用（X-Ops-Internal-Token）：{allowed, staff_id, reason}
 *   POST /internal/ops/2fa/check {token, user_id}                        业务服务用：{valid, staff_id}
 *   GET  /internal/ops/staff/map                                         业务服务用：{v, users: {user_id: staff_id}}
 */
class InternalController
{
    public function resolve(Request $request): JsonResponse
    {
        $uid = (int) $request->query('user_id', 0);
        $cid = (int) $request->query('company_id', 0);
        if ($uid <= 0) {
            return Api::fail('VALIDATION_FAILED', 'user_id 必填', 422);
        }
        $staff = Directory::staffByUser($uid);
        if ($staff === null && $cid > 0) {
            $staff = Directory::enrollIfSuper($uid, $cid, strtolower((string) $request->query('role', '')), (string) $request->query('name', ''));
        }
        if ($staff === null) {
            return Api::ok(['is_staff' => false, 'active' => false, 'staff_id' => null, 'is_super' => false, 'perms' => [], 'scopes' => (object) [],
                'totp_enabled' => false, 'menu_all' => false, 'menu_keys' => [], 'governed_menus' => Directory::governedMenus(), 'stepup_perms' => Catalog::stepUpKeys()]);
        }
        $p = Directory::profile($staff);

        return Api::ok([
            'is_staff' => true,
            'active' => $p['active'],
            'inactive_reason' => $p['inactive_reason'],
            'staff_id' => $p['staff_id'],
            'name' => $p['name'],
            'is_super' => $p['is_super'],
            'perms' => $p['perms'],
            'scopes' => (object) $p['scopes'],
            'totp_enabled' => $p['totp_enabled'],
            'menu_all' => $p['active'] && $p['is_super'],
            'menu_keys' => $p['active'] ? Directory::menuKeys($p['perms']) : [],
            'governed_menus' => Directory::governedMenus(),
            'stepup_perms' => Catalog::stepUpKeys(),
        ]);
    }

    public function check(Request $request): JsonResponse
    {
        $uid = (int) $request->query('user_id', 0);
        $perm = (string) $request->query('perm', '');
        if ($uid <= 0 || ! Catalog::exists($perm)) {
            return Api::fail('VALIDATION_FAILED', 'user_id 与有效的 perm 必填', 422);
        }
        $staff = Directory::staffByUser($uid);
        if ($staff === null) {
            return Api::ok(['allowed' => false, 'staff_id' => null, 'reason' => 'not_staff']);
        }
        $p = Directory::profile($staff);
        if (! $p['active']) {
            return Api::ok(['allowed' => false, 'staff_id' => $p['staff_id'], 'reason' => 'disabled']);
        }
        $ok = $p['is_super'] || in_array($perm, $p['perms'], true);

        return Api::ok(['allowed' => $ok, 'staff_id' => $p['staff_id'], 'reason' => $ok ? null : 'missing_perm']);
    }

    public function twoFactorCheck(Request $request): JsonResponse
    {
        $token = $request->input('token');
        $uid = (int) $request->input('user_id', 0);
        $v = is_string($token) ? VerifyToken::verify((string) config('ops.verify_secret', ''), $token, $uid) : null;
        if ($v !== null) {
            $staff = Directory::staff($v['sid']);
            if ($staff === null || (int) $staff->linked_user_id !== $uid || Directory::inactiveReason($staff) !== null) {
                $v = null;
            }
        }

        return Api::ok(['valid' => $v !== null, 'staff_id' => $v['sid'] ?? null, 'expires_at' => $v === null ? null : date(DATE_ATOM, $v['exp'])]);
    }

    public function map(): JsonResponse
    {
        $m = StaffMap::build();

        return Api::ok(['v' => 1, 'at' => $m['at'], 'users' => (object) $m['users']]);
    }
}
