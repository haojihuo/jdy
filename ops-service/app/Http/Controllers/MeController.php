<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Http\Actor;
use App\Rbac\Catalog;
use App\Rbac\Directory;
use App\Rbac\RoleChangeService;
use App\Support\Api;
use App\TwoFactor\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 本人（@self）：/ops/me、/ops/me/menu-perms、/ops/me/permissions、/ops/2fa/* */
class MeController
{
    public function me(Request $request): JsonResponse
    {
        $a = Actor::of($request);
        if ($a === null) {
            return Api::ok(['is_staff' => false, 'active' => false, 'staff' => null, 'roles' => [], 'perms' => [], 'scopes' => (object) [],
                'totp_enabled' => false, 'is_super' => false]);
        }

        return Api::ok([
            'is_staff' => true,
            'active' => $a['active'],
            'staff' => ['id' => $a['staff_id'], 'user_id' => $a['user_id'], 'name' => $a['name'], 'status' => $a['status'],
                'inactive_reason' => $a['inactive_reason'], 'expires_at' => $a['expires_at']],
            'roles' => $a['roles'],
            'perms' => $a['perms'],
            'scopes' => (object) $a['scopes'],
            'totp_enabled' => $a['totp_enabled'],
            'is_super' => $a['is_super'],
            // FD8 F2：首位超管引导提示（只有一位在职超管时，前端提示怎样产生第二位、谁来确认）
            'bootstrap' => [
                'single_super' => Directory::activeSuperCount() === 1,
                'pending_super_grants' => $a['active'] ? app(RoleChangeService::class)->pendingBootstrapCount() : 0,
            ],
        ]);
    }

    /** F5：{all, menu_keys, governed}（all = 超管；非员工 / 停用 = 空） */
    public function menuPerms(Request $request): JsonResponse
    {
        $a = Actor::of($request);
        $active = $a !== null && $a['active'];

        return Api::ok([
            'all' => $active && $a['is_super'],
            'menu_keys' => $active ? Directory::menuKeys($a['perms']) : [],
            'governed' => Directory::governedMenus(),
        ]);
    }

    public function permissions(Request $request): JsonResponse
    {
        $a = Actor::of($request);
        $active = $a !== null && $a['active'];
        $by = Catalog::byKey();

        return Api::ok(['items' => $active ? array_values(array_map(fn ($k) => $by[$k], $a['perms'])) : []]);
    }

    public function setup(Request $request, TwoFactorService $tfa): JsonResponse
    {
        $a = Actor::requireStaff($request);
        $out = $tfa->setup($this->staff($a));
        Audit::log($request, 'ops.2fa.setup', 2, 'ops_staff', $a['staff_id']);

        return Api::ok($out);
    }

    public function enable(Request $request, TwoFactorService $tfa): JsonResponse
    {
        $a = Actor::requireStaff($request);
        $tfa->enable($this->staff($a), $this->code($request));
        Audit::log($request, 'ops.2fa.enable', 3, 'ops_staff', $a['staff_id']);

        return Api::ok(['totp_enabled' => true]);
    }

    public function verify(Request $request, TwoFactorService $tfa): JsonResponse
    {
        $a = Actor::requireStaff($request);
        try {
            $out = $tfa->verify($this->staff($a), $this->code($request));
        } catch (\App\Support\OpsException $e) {
            Audit::log($request, 'ops.2fa.verify', 2, 'ops_staff', $a['staff_id'], [], 'failure', $e->errorCode);
            throw $e;
        }
        Audit::log($request, 'ops.2fa.verify', 2, 'ops_staff', $a['staff_id']);

        return Api::ok($out);
    }

    public function disable(Request $request, TwoFactorService $tfa): JsonResponse
    {
        $a = Actor::requireStaff($request);
        $tfa->disable($this->staff($a), $this->code($request));
        Audit::log($request, 'ops.2fa.disable', 3, 'ops_staff', $a['staff_id']);

        return Api::ok(['totp_enabled' => false]);
    }

    /** @param array<string, mixed> $a */
    private function staff(array $a): object
    {
        return Directory::staff((int) $a['staff_id']);
    }

    private function code(Request $request): string
    {
        $code = $request->input('code');
        if (! is_string($code) && ! is_int($code)) {
            throw new \App\Support\OpsException('VALIDATION_FAILED', '请输入 6 位验证码', 422);
        }
        $code = preg_replace('/\s+/', '', (string) $code);
        if (preg_match('/^\d{6}$/', (string) $code) !== 1) {
            throw new \App\Support\OpsException('VALIDATION_FAILED', '请输入 6 位验证码', 422);
        }

        return (string) $code;
    }
}
