<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Http\Actor;
use App\Rbac\RoleChangeService;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 角色变更单：X4 同形四个接口（base = /api/v1/ops/roles）。
 *   GET  changes?status=pending|history|all&limit=50&subject=staff:3   查看：role:view / staff:view / role:approve
 *   POST changes/{id}/approve {note?}     复核：role:approve + 2FA 凭证；不能复核自己提交的、不能复核给自己授角色的
 *   POST changes/{id}/reject  {reason}    复核：role:approve + 2FA 凭证
 *   POST changes/{id}/withdraw {reason?}  本人
 * FD8 F2：首位超管引导（只有一位在职超管时由他提交的「授予超级管理员」单）见 RoleChangeService::isBootstrapSuperGrant。
 */
class RoleChangeController
{
    public function index(Request $request, RoleChangeService $svc): JsonResponse
    {
        $a = Actor::requireStaff($request);
        if (! Actor::has($a, 'ops:system:role:view') && ! Actor::has($a, 'ops:system:staff:view') && ! Actor::has($a, 'ops:system:role:approve')) {
            // FD8 F2：首位超管引导期，没有查看权的员工也能看到等他确认的「授予超级管理员」单（只看这几张）
            $items = DB::table('ops_role_changes')->where('status', 'pending')->where('kind', 'staff.roles')->orderByDesc('id')->limit(20)->get()
                ->filter(fn ($c) => $svc->isBootstrapSuperGrant($c))->values();
            if ($items->isEmpty()) {
                Actor::requirePerm($request, 'ops:system:role:view', 'ops:system:staff:view', 'ops:system:role:approve');
            }

            return Api::ok(['items' => $items->map(fn ($c) => $svc->present($c, $a))->all(), 'pending_count' => $items->count()]);
        }
        $status = (string) $request->query('status', 'all');
        $limit = max(1, min(200, (int) $request->query('limit', 50)));
        $q = DB::table('ops_role_changes')->orderByDesc('id');
        if ($status === 'pending') {
            $q->where('status', 'pending');
        } elseif ($status === 'history') {
            $q->where('status', '<>', 'pending');
        }
        $subject = (string) $request->query('subject', '');
        if (preg_match('/^(role|staff):\d+$/', $subject) === 1) {
            $q->where('subject_key', $subject);
        }
        $items = $q->limit($limit)->get()->map(fn ($c) => $svc->present($c, $a))->all();

        return Api::ok(['items' => $items, 'pending_count' => DB::table('ops_role_changes')->where('status', 'pending')->count()]);
    }

    public function approve(Request $request, int $id, RoleChangeService $svc): JsonResponse
    {
        $bootstrap = $this->bootstrapActor($request, $id, $svc);
        $a = $bootstrap ?? Actor::requirePerm($request, 'ops:system:role:approve');
        Actor::requireStepUp($request, $a);
        $note = $request->input('note');
        try {
            $c = $svc->approve($a, $id, is_string($note) ? $note : null);
            $selfReview = (int) $c->requested_by_staff_id === (int) $a['staff_id'];
        } catch (\App\Support\OpsException $e) {
            Audit::log($request, 'ops.role.change_approve', 3, 'ops_role_change', $id, [], 'failure', $e->errorCode);
            throw $e;
        }
        Audit::log($request, 'ops.role.change_approve', 3, 'ops_role_change', $id, ['kind' => $c->kind, 'subject' => $c->subject_key,
            'requested_by_staff_id' => $c->requested_by_staff_id, 'self_review' => $selfReview, 'bootstrap_super_grant' => $bootstrap !== null]);

        return Api::ok($svc->present($c, $a));
    }

    public function reject(Request $request, int $id, RoleChangeService $svc): JsonResponse
    {
        $a = $this->bootstrapActor($request, $id, $svc) ?? Actor::requirePerm($request, 'ops:system:role:approve');
        Actor::requireStepUp($request, $a);
        $c = $svc->reject($a, $id, (string) $request->input('reason', ''));
        Audit::log($request, 'ops.role.change_reject', 3, 'ops_role_change', $id, ['kind' => $c->kind, 'subject' => $c->subject_key]);

        return Api::ok($svc->present($c, $a));
    }

    public function withdraw(Request $request, int $id, RoleChangeService $svc): JsonResponse
    {
        $a = Actor::requireStaff($request);
        $reason = $request->input('reason');
        $c = $svc->withdraw($a, $id, is_string($reason) ? $reason : null);
        Audit::log($request, 'ops.role.change_withdraw', 2, 'ops_role_change', $id, ['kind' => $c->kind, 'subject' => $c->subject_key]);

        return Api::ok($svc->present($c, $a));
    }

    /**
     * FD8 F2：首位超管引导期的「授予超级管理员」单，没有复核权的在职员工也能确认 / 拒绝（规则见 RoleChangeService::isBootstrapSuperGrant）。
     * 不是这种单子返回 null，按常规要 role:approve。
     *
     * @return array<string, mixed>|null
     */
    private function bootstrapActor(Request $request, int $id, RoleChangeService $svc): ?array
    {
        $a = Actor::of($request);
        if ($a === null || ! $a['active'] || Actor::has($a, 'ops:system:role:approve')) {
            return null;
        }
        $c = DB::table('ops_role_changes')->where('id', $id)->first();

        return $c !== null && $svc->isBootstrapSuperGrant($c) ? $a : null;
    }
}
